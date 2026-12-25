<?php

declare(strict_types=1);

namespace PakPay\PakPay;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Manager;
use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\Drivers\EasyPaisaDriver;
use PakPay\PakPay\Drivers\JazzCashDriver;
use PakPay\PakPay\Drivers\NayaPayDriver;
use PakPay\PakPay\Drivers\PayFastDriver;
use PakPay\PakPay\Drivers\RaastDriver;
use PakPay\PakPay\Drivers\SafepayDriver;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Events\PaymentFailed;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Events\PaymentRefunded;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\PaymentMismatchException;
use PakPay\PakPay\Exceptions\UnsupportedFlowException;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Support\AnnouncingGatewayDriver;
use PakPay\PakPay\Support\ClaimStore;
use PakPay\PakPay\Support\Growth;
use PakPay\PakPay\Support\Redactor;
use PakPay\PakPay\Testing\FakeGatewayDriver;
use PakPay\PakPay\WhatsApp\WhatsAppClient;

/**
 * Factory + facade root for PakPay.
 *
 * Resolves and caches gateway drivers via Laravel's Manager pattern, and
 * proxies the contract methods to the default gateway so callers can write
 * either `PakPay::gateway('jazzcash')->checkout($r)` or just
 * `PakPay::checkout($r)` (using the configured default).
 *
 * @mixin GatewayDriver
 */
class PakPayManager extends Manager
{
    /** Set by fake(): every gateway (profiles included) resolves to it. */
    private ?FakeGatewayDriver $fakeDriver = null;

    /** @var array<string, AnnouncingGatewayDriver> */
    private array $wrappedDrivers = [];

    /**
     * The default gateway key, from config('pakpay.default').
     */
    public function getDefaultDriver(): string
    {
        $default = $this->config->get('pakpay.default', 'jazzcash');

        if (! is_string($default) || trim($default) === '') {
            throw GatewayException::fromResponse(
                'pakpay',
                'No default gateway configured. Set PAKPAY_GATEWAY to one of: '
                .'jazzcash, easypaisa, safepay, nayapay, payfast, raast.'
            );
        }

        return self::normaliseGatewayName($default);
    }

    /**
     * Accept the spellings merchants actually type: JazzCash, jazz-cash,
     * Easy Paisa, naya_pay — all resolve to the canonical driver key.
     * Unknown names are returned as-is so custom drivers keep working.
     */
    public static function normaliseGatewayName(string $name): string
    {
        $key = strtolower(str_replace(['-', '_', ' '], '', trim($name)));

        return [
            'jazzcash' => 'jazzcash',
            'easypaisa' => 'easypaisa',
            'safepay' => 'safepay',
            'nayapay' => 'nayapay',
            'payfast' => 'payfast',
            'raast' => 'raast',
        ][$key] ?? trim($name);
    }

    /**
     * Resolve a gateway driver by key (alias of driver()).
     *
     * @param  string|null  $name  e.g. "jazzcash", "easypaisa". Null = default.
     */
    /**
     * Resolve a gateway, optionally for a named merchant profile:
     * config('pakpay.gateways.jazzcash.profiles.shop2') overrides the base
     * credentials, for multi-merchant / multi-shop setups. A per-gateway
     * 'mode' in config overrides the global PAKPAY_MODE for that gateway.
     */
    public function gateway(?string $name = null, ?string $profile = null): GatewayDriver
    {
        // fake() swaps EVERY gateway: a profile lookup must not bypass it
        // and build a real driver with real credentials in app tests.
        if ($this->fakeDriver !== null) {
            return $this->fakeDriver;
        }

        if ($profile !== null) {
            return $this->profileDriver($name ?? $this->getDefaultDriver(), $profile);
        }

        $resolved = $name === null ? null : self::normaliseGatewayName($name);

        try {
            /** @var GatewayDriver $driver */
            $driver = $this->driver($resolved);
        } catch (\InvalidArgumentException $e) {
            throw GatewayException::fromResponse(
                'pakpay',
                'Unknown gateway ['.($name ?? $this->getDefaultDriver()).']. Known gateways: '
                .'jazzcash, easypaisa, safepay, nayapay, payfast, raast.'
            );
        }

        // Wrap every gateway so PaymentPaid/Failed/Refunded, logging and
        // WhatsApp receipts fire on the gateway('x')->... path too, not
        // only through the facade proxies.
        if ($driver instanceof AnnouncingGatewayDriver) {
            return $driver;
        }
        $key = $resolved ?? $this->getDefaultDriver();

        return $this->wrappedDrivers[$key] ??= new AnnouncingGatewayDriver($driver,
            fn (PaymentResult $r, ?PaymentRequest $req) => $this->announce($r, $req),
            fn (RefundResult $r) => $this->announceRefund($r));
    }

    private function profileDriver(string $name, string $profile): GatewayDriver
    {
        $resolved = self::normaliseGatewayName($name);
        $base = $this->gatewayConfig($resolved);
        $override = $base['profiles'][$profile] ?? null;

        if (! is_array($override)) {
            throw GatewayException::fromResponse(
                'pakpay',
                "No profile [{$profile}] configured for gateway [{$resolved}]."
            );
        }

        // Multi-merchant isolation: credentials/secrets are NEVER inherited
        // from the base merchant. A profile that omits one would otherwise
        // silently charge/refund through the wrong merchant's account, so
        // every credential set on the base must be set on the profile too.
        $credentialKeys = ['merchant_id', 'merchant_name', 'password', 'integrity_salt',
            'store_id', 'hash_key', 'account_num', 'client_key', 'secret_key',
            'webhook_secret', 'api_key', 'secured_key', 'secret'];
        $missing = [];
        foreach ($credentialKeys as $key) {
            $baseValue = $base[$key] ?? null;
            $profileValue = $override[$key] ?? null;
            if (is_string($baseValue) && $baseValue !== ''
                && (! is_string($profileValue) || $profileValue === '')) {
                $missing[] = $key;
            }
            unset($base[$key]);
        }
        if ($missing !== []) {
            throw GatewayException::fromResponse(
                'pakpay',
                "Profile [{$profile}] for gateway [{$resolved}] is missing its own credential(s): "
                .implode(', ', $missing)
                .'. Profile credentials are never inherited from the base merchant.'
            );
        }

        $config = array_replace_recursive($base, $override);
        unset($config['profiles']);
        $mode = $this->modeFor($resolved, $config);

        $class = [
            'jazzcash' => JazzCashDriver::class,
            'easypaisa' => EasyPaisaDriver::class,
            'safepay' => SafepayDriver::class,
            'nayapay' => NayaPayDriver::class,
            'payfast' => PayFastDriver::class,
            'raast' => RaastDriver::class,
        ][$resolved] ?? null;

        if ($class === null) {
            throw GatewayException::fromResponse('pakpay', "Unknown gateway [{$name}].");
        }

        return new AnnouncingGatewayDriver(new $class($config, $mode),
            fn (PaymentResult $r, ?PaymentRequest $req) => $this->announce($r, $req),
            fn (RefundResult $r) => $this->announceRefund($r),
            $profile);
    }

    /** Per-gateway mode override, falling back to the global mode. */
    private function modeFor(string $gateway, ?array $config = null): string
    {
        $config ??= $this->gatewayConfig($gateway);
        $mode = $config['mode'] ?? null;

        if ($mode === null) {
            return $this->mode();
        }

        $mode = is_string($mode) ? strtolower(trim($mode)) : '';

        if (! in_array($mode, ['sandbox', 'production'], true)) {
            throw GatewayException::fromResponse(
                'pakpay',
                "Invalid mode [{$mode}] for gateway [{$gateway}]: use 'sandbox' or 'production'."
            );
        }

        return $mode;
    }

    /**
     * Build the JazzCash driver instance.
     */
    protected function createJazzcashDriver(): GatewayDriver
    {
        return new JazzCashDriver($this->gatewayConfig('jazzcash'), $this->modeFor('jazzcash'));
    }

    /**
     * Build the EasyPaisa driver instance.
     */
    protected function createEasypaisaDriver(): GatewayDriver
    {
        return new EasyPaisaDriver($this->gatewayConfig('easypaisa'), $this->modeFor('easypaisa'));
    }

    /**
     * Build the Safepay driver instance.
     */
    protected function createSafepayDriver(): GatewayDriver
    {
        return new SafepayDriver($this->gatewayConfig('safepay'), $this->modeFor('safepay'));
    }

    /**
     * Build the NayaPay driver instance.
     */
    protected function createNayapayDriver(): GatewayDriver
    {
        return new NayaPayDriver($this->gatewayConfig('nayapay'), $this->modeFor('nayapay'));
    }

    /**
     * Build the PayFast driver instance.
     */
    protected function createPayfastDriver(): GatewayDriver
    {
        return new PayFastDriver($this->gatewayConfig('payfast'), $this->modeFor('payfast'));
    }

    /**
     * Build the Raast driver instance (scaffold).
     */
    protected function createRaastDriver(): GatewayDriver
    {
        return new RaastDriver($this->gatewayConfig('raast'), $this->modeFor('raast'));
    }

    /**
     * Resolve the per-gateway config array.
     *
     * @return array<string, mixed>
     *
     * @throws GatewayException If the gateway is not configured.
     */
    protected function gatewayConfig(string $gateway): array
    {
        /** @var array<string, mixed>|null $config */
        $config = $this->config->get("pakpay.gateways.{$gateway}");

        if (! is_array($config)) {
            throw GatewayException::fromResponse($gateway, "No configuration found for gateway [{$gateway}] in config/pakpay.php.");
        }

        return $config;
    }

    /**
     * The global sandbox/production mode.
     */
    protected function mode(): string
    {
        $mode = $this->config->get('pakpay.mode', 'sandbox');
        $mode = is_string($mode) ? strtolower(trim($mode)) : '';

        if (! in_array($mode, ['sandbox', 'production'], true)) {
            throw GatewayException::fromResponse(
                'pakpay',
                "Invalid PAKPAY_MODE [{$mode}]: use 'sandbox' or 'production'. "
                .'Refusing to guess, because a typo must never silently send real payments to a sandbox.'
            );
        }

        return $mode;
    }

    /**
     * Proxy: start a hosted checkout on the default gateway.
     */
    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->gateway()->checkout($request);
    }

    /**
     * Start hosted checkout and get the transaction id/tracker back with the
     * redirect, so it can be stored against the order for status() checks.
     */
    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        $driver = $this->gateway();

        return method_exists($driver, 'beginCheckout')
            ? $driver->beginCheckout($request)
            : new CheckoutSession($driver->checkout($request), null, null, $request->orderId);
    }

    /** Does the default gateway support a capability, e.g. supports('refund')? */
    public function supports(string $capability): bool
    {
        $driver = $this->gateway();

        return method_exists($driver, 'supports') && $driver->supports($capability);
    }

    /**
     * Safepay Smart Button data via the facade (default gateway must be Safepay).
     *
     * @return array<string, string|null>
     */
    public function smartButtonData(PaymentRequest $request): array
    {
        $driver = $this->gateway();

        if (! method_exists($driver, 'smartButtonData')) {
            throw UnsupportedFlowException::make('pakpay', 'smartButtonData');
        }

        return $driver->smartButtonData($request);
    }

    /** Hosted-checkout form HTML via the facade (JazzCash). */
    public function checkoutForm(PaymentRequest $request): string
    {
        $driver = $this->gateway();

        if (! method_exists($driver, 'checkoutForm')) {
            throw UnsupportedFlowException::make('pakpay', 'checkoutForm');
        }

        return $driver->checkoutForm($request);
    }

    /**
     * Swap every gateway for an in-memory fake for your app tests.
     * Returns the fake so tests can queue results and assert calls.
     */
    public function fake(): FakeGatewayDriver
    {
        $fake = new FakeGatewayDriver($this->getDefaultDriver());
        $this->fakeDriver = $fake;

        foreach (['jazzcash', 'easypaisa', 'safepay', 'nayapay', 'payfast', 'raast'] as $name) {
            $this->extend($name, static fn (): FakeGatewayDriver => $fake);
        }

        $this->forgetDrivers();

        return $fake;
    }

    /**
     * Register a gateway callback route with CSRF exemption handled, so the
     * gateway POST does not die with 419. The handler receives the verified
     * PaymentResult and the request; return your own response.
     *
     * PakPay::callbackRoute('jazzcash', function ($result) { ... });
     */
    public function callbackRoute(string $gateway, callable $handler, ?string $uri = null, ?callable $expected = null): \Illuminate\Routing\Route
    {
        $uri ??= 'pakpay/callback/'.self::normaliseGatewayName($gateway);

        $route = Route::post($uri, function (Request $request) use ($gateway, $handler, $expected) {
            $driver = $this->gateway($gateway);
            // $expected($result,$request) may return [orderId, amountPaisa, currency?]:
            // match is enforced BEFORE PaymentPaid/WhatsApp receipt fires.
            $result = $driver instanceof AnnouncingGatewayDriver
                ? $driver->verifyCallbackChecked($request, function (PaymentResult $r) use ($expected, $request): void {
                    $exp = $expected ? $expected($r, $request) : null;
                    if (is_array($exp) && isset($exp[0], $exp[1])) {
                        $this->assertExpected($r, (string) $exp[0], (int) $exp[1], isset($exp[2]) ? (string) $exp[2] : null);
                    }
                })
                : $driver->verifyCallback($request);

            return $handler($result, $request);
        });

        $csrf = 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken';
        if (class_exists($csrf)) {
            $route->withoutMiddleware([$csrf]);
        }

        return $route;
    }

    /** Fire paid/failed events and (opt-in) log a redacted result. */
    private function assertExpected(PaymentResult $result, string $orderId, int $amount, ?string $currency = null): void
    {
        if ($result->isPaid() && ! $result->matches($orderId, $amount, $currency)) {
            throw PaymentMismatchException::make($orderId, $result->orderId, $amount, $result->amount);
        }
    }

    private function announce(PaymentResult $result, ?PaymentRequest $request = null): void
    {
        if ($request !== null) {
            $this->assertExpected($result, $request->orderId, $request->amount, $request->currency);
        }
        // A duplicate IPN/webhook delivery must never fire paid/failed again.
        if ($result->isDuplicate()) {
            $this->logResult('payment.duplicate', $result->toArray(), $result->orderId ?? $result->transactionId);

            return;
        }

        if ($result->isPaid()) {
            Event::dispatch(new PaymentPaid($result));
        } elseif ($result->state === 'failed' || $result->state === 'cancelled') {
            Event::dispatch(new PaymentFailed($result));
        }

        $this->logResult('payment', $result->toArray(), $result->orderId ?? $result->transactionId);
    }

    /** @param array<string, mixed> $data */
    private function logResult(string $kind, array $data, ?string $correlationId): void
    {
        if (! config('pakpay.logging.enabled', false)) {
            return;
        }

        $data['raw'] = Redactor::redact(is_array($data['raw'] ?? null) ? $data['raw'] : []);
        $data['correlation_id'] = $correlationId;

        Log::channel(config('pakpay.logging.channel'))->info("pakpay.{$kind}", $data);
    }

    /**
     * Proxy: direct charge on the default gateway.
     */
    public function charge(PaymentRequest $request): PaymentResult
    {
        $result = $this->gateway()->charge($request);
        if ($this->fakeDriver !== null) {
            $this->announce($result, $request);
        }

        return $result;
    }

    /**
     * Proxy: verify a callback on the default gateway.
     */
    public function verifyCallback(Request $request, ?string $expectedOrderId = null, ?int $expectedAmount = null, ?string $expectedCurrency = null): PaymentResult
    {
        $driver = $this->gateway();
        if ($driver instanceof AnnouncingGatewayDriver) {
            return $driver->verifyCallbackChecked($request, function (PaymentResult $r) use ($expectedOrderId, $expectedAmount, $expectedCurrency): void {
                if ($expectedOrderId !== null && $expectedAmount !== null) {
                    $this->assertExpected($r, $expectedOrderId, $expectedAmount, $expectedCurrency);
                }
            });
        }

        $result = $driver->verifyCallback($request);
        if ($this->fakeDriver !== null) {
            if ($expectedOrderId !== null && $expectedAmount !== null) {
                $this->assertExpected($result, $expectedOrderId, $expectedAmount, $expectedCurrency);
            }
            $this->announce($result);
        }

        return $result;
    }

    /** IPN-miss recovery: confirm one txn via status(); paid fires PaymentPaid once. */
    public function reconcileTransaction(?string $gateway, string $txnId, ?string $expectedOrderId = null, ?int $expectedAmount = null, ?string $expectedCurrency = null): PaymentResult
    {
        $driver = $this->gateway($gateway);
        $status = $driver->status($txnId);
        $result = new PaymentResult(
            gateway: $status->gateway ?? $gateway,
            success: $status->isPaid(),
            state: $status->state,
            transactionId: $status->transactionId,
            orderId: $expectedOrderId,
            amount: $status->amount,
            gatewayCode: $status->gatewayCode,
            message: $status->message,
            raw: $status->rawPayload(),
            currency: $status->currency,
        );
        if ($expectedOrderId !== null && $expectedAmount !== null) {
            $this->assertExpected($result, $expectedOrderId, $expectedAmount, $expectedCurrency);
        }
        if ($result->isPaid()) {
            // Single-use claim so reconcile + late IPN cannot announce twice
            // through this path; duplicate flag tells caller it was done.
            $key = 'pakpay:reconciled:'.($result->gateway ?? 'default').':'.hash('sha256', $txnId);
            if (! ClaimStore::add($key, (int) config('pakpay.callback_replay_ttl', 604800))) {
                return new PaymentResult(gateway: $result->gateway, success: true, state: $result->state, transactionId: $txnId, orderId: $expectedOrderId, amount: $result->amount, gatewayCode: $result->gatewayCode, message: $result->message, raw: $result->rawPayload(), duplicate: true, currency: $result->currency);
            }
        }
        $this->announce($result);

        return $result;
    }

    /**
     * Proxy: refund on the default gateway.
     *
     * Pass an idempotency key for a partial refund you may legitimately
     * repeat at the same amount; without one, the transaction id + amount
     * pair is the key and an identical repeat is refused.
     */
    public function refund(string $txnId, int $amount, ?string $idempotencyKey = null, ?int $paidAmount = null, ?int $alreadyRefunded = null): RefundResult
    {
        if ($paidAmount !== null) {
            $this->assertPartialRefundAllowed($paidAmount, $alreadyRefunded ?? 0, $amount);
        }
        $driver = $this->gateway();
        $inner = $driver instanceof AnnouncingGatewayDriver ? $driver->inner() : $driver;
        // Custom drivers may implement only the contract's refund($txnId, $amount).
        // An idempotency key such a driver cannot honour must fail loudly,
        // never be silently dropped while money moves.
        if ($idempotencyKey !== null
            && (new \ReflectionMethod($inner, 'refund'))->getNumberOfParameters() < 3) {
            throw GatewayException::fromResponse(
                'pakpay',
                'This gateway driver does not accept an idempotency key for refund(); '
                .'refusing to drop it silently.'
            );
        }
        $result = (new \ReflectionMethod($inner, 'refund'))->getNumberOfParameters() >= 3
            ? call_user_func([$driver, 'refund'] /* @phpstan-ignore arguments.count */, $txnId, $amount, $idempotencyKey)
            : $driver->refund($txnId, $amount);
        if ($this->fakeDriver !== null) {
            $this->announceRefund($result);
        }

        return $result;
    }

    private function announceRefund(RefundResult $result): void
    {
        if ($result->success) {
            Event::dispatch(new PaymentRefunded($result));
        }
        $this->logResult('refund', $result->toArray(), $result->transactionId);
    }

    /**
     * How much of a captured payment can still be refunded, in paisa.
     */
    public function remainingRefundable(int $paidAmount, int $alreadyRefunded): int
    {
        if ($paidAmount < 0 || $alreadyRefunded < 0) {
            throw new ValidationException('Paid and already-refunded amounts must not be negative.', 'pakpay');
        }

        return max(0, $paidAmount - $alreadyRefunded);
    }

    /**
     * Guard a partial refund against refunding more than was captured.
     *
     * The package cannot know your order's refund history, so pass the
     * captured amount and the total already refunded from your own records.
     *
     * @throws GatewayException When the refund would exceed the captured amount.
     */
    public function assertPartialRefundAllowed(int $paidAmount, int $alreadyRefunded, int $refundAmount): void
    {
        if ($refundAmount <= 0) {
            throw GatewayException::fromResponse('pakpay', 'Refund amount must be a positive amount in paisa.');
        }

        if ($alreadyRefunded < 0 || $paidAmount < 0) {
            throw GatewayException::fromResponse('pakpay', 'Paid and already-refunded amounts must not be negative.');
        }

        if ($alreadyRefunded + $refundAmount > $paidAmount) {
            throw GatewayException::fromResponse(
                'pakpay',
                "Refund of {$refundAmount} paisa would exceed the captured amount: "
                ."{$alreadyRefunded} of {$paidAmount} paisa already refunded."
            );
        }
    }

    /**
     * A shareable payment link: starts hosted checkout and returns its URL
     * with the transaction id, for invoices / WhatsApp / email.
     *
     * @return array{url: string, transaction_id: string|null, gateway: string|null, order_id: string}
     */
    public function paymentLink(PaymentRequest $request): array
    {
        $session = $this->beginCheckout($request);

        return [
            'url' => $session->redirect->getTargetUrl(),
            'transaction_id' => $session->transactionId,
            'gateway' => $session->gateway,
            'order_id' => $request->orderId,
        ];
    }

    /**
     * Durable signed payment link: encrypted payload + expiry, checkout
     * starts at click time. Share on WhatsApp/email; default 24h expiry
     * (pakpay.payment_link_expiry_minutes). Revoke with revokePaymentLink().
     *
     * @return array{url: string, token: string, expires_at: int, order_id: string, amount: int, gateway: string}
     */
    public function createPaymentLink(PaymentRequest $request, ?string $gateway = null, ?int $expiryMinutes = null): array
    {
        $gateway = self::normaliseGatewayName($gateway ?? $this->getDefaultDriver());
        $minutes = $expiryMinutes ?? (int) config('pakpay.payment_link_expiry_minutes', 1440);
        if ($minutes <= 0) {
            throw new ValidationException('Payment link expiry must be positive minutes.', 'pakpay');
        }
        $exp = time() + $minutes * 60;
        $payload = [
            'jti' => (string) \Illuminate\Support\Str::uuid(),
            'exp' => $exp,
            'gateway' => $gateway,
            'amount' => $request->amount,
            'order_id' => $request->orderId,
            'currency' => $request->currency,
            'description' => $request->description,
            'return_url' => $request->returnUrl,
            'cancel_url' => $request->cancelUrl,
            'meta' => $request->meta,
            'idempotency_key' => $request->idempotencyKey,
            'customer' => $request->customer === null ? null : [
                'name' => $request->customer->name,
                'email' => $request->customer->email,
                'mobile' => $request->customer->mobile,
            ],
        ];
        $token = \Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));

        return [
            'url' => route('pakpay.paylink', ['token' => $token]),
            'token' => $token,
            'expires_at' => $exp,
            'order_id' => $request->orderId,
            'amount' => $request->amount,
            'gateway' => $gateway,
        ];
    }

    /** Revoke a durable payment link before its expiry. */
    public function revokePaymentLink(string $token): void
    {
        try {
            $payload = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new ValidationException('Invalid payment link token.', 'pakpay');
        }
        $ttl = max(60, (int) ($payload['exp'] ?? time()) - time());
        \Illuminate\Support\Facades\Cache::put(
            'pakpay:paylink-revoked:'.hash('sha256', (string) ($payload['jti'] ?? '')), 1, $ttl);
    }

    /**
     * Signed simulated callback for local testing (jazzcash/easypaisa/
     * nayapay/safepay). See CallbackSimulator.
     *
     * @return array{payload: array<string, mixed>, headers: array<string, string>, raw: string|null}
     */
    public function simulateCallback(string $gateway, string $orderId, int $amount, string $state = 'paid', ?string $transactionId = null): array
    {
        $gateway = self::normaliseGatewayName($gateway);

        return \PakPay\PakPay\Testing\CallbackSimulator::make(
            $this->gateway($gateway), $gateway, $orderId, $amount, $state, $transactionId);
    }

    /** Void an authorized, uncaptured transaction where the gateway supports it. */
    public function void(string $txnId, ?string $idempotencyKey = null): PaymentStatus
    {
        $driver = $this->gateway();
        $inner = $driver instanceof AnnouncingGatewayDriver ? $driver->inner() : $driver;

        if (! method_exists($inner, 'void')) {
            throw UnsupportedFlowException::make('pakpay', 'void');
        }

        if ($idempotencyKey !== null
            && (new \ReflectionMethod($inner, 'void'))->getNumberOfParameters() < 2) {
            throw GatewayException::fromResponse(
                'pakpay',
                'This gateway driver does not accept an idempotency key for void(); '
                .'refusing to drop it silently.'
            );
        }

        return (new \ReflectionMethod($inner, 'void'))->getNumberOfParameters() >= 2
            ? $driver->void($txnId, $idempotencyKey)
            : $driver->void($txnId);
    }

    /**
     * Settlement/reconciliation summary over payment results: counts and
     * paisa totals by state, plus fee/net when the gateway reported them
     * in the raw payload.
     *
     * @param  iterable<PaymentResult>  $results
     * @return array<string, mixed>
     */
    public function reconcile(iterable $results): array
    {
        $summary = ['count' => 0, 'paid_count' => 0, 'paid_amount' => 0, 'failed_count' => 0, 'fee' => 0, 'net' => 0, 'duplicate_count' => 0];

        foreach ($results as $result) {
            // A duplicate IPN delivery is the same money, not new money:
            // counting it would double the settlement totals.
            if ($result->isDuplicate()) {
                $summary['duplicate_count']++;

                continue;
            }
            $summary['count']++;
            if ($result->isPaid()) {
                $summary['paid_count']++;
                $summary['paid_amount'] += $result->amount ?? 0;
            } elseif ($result->state === 'failed' || $result->state === 'cancelled') {
                $summary['failed_count']++;
            }
            $fee = $result->raw['fee'] ?? $result->raw['data']['fee'] ?? null;
            $net = $result->raw['net'] ?? $result->raw['data']['net'] ?? null;
            if (is_numeric($fee)) {
                $summary['fee'] += (int) round(((float) $fee) * 100);
            }
            if (is_numeric($net)) {
                $summary['net'] += (int) round(((float) $net) * 100);
            }
        }

        return $summary;
    }

    /** COD order ko online payment mein badlo: WhatsApp link with checkout. */
    public function codToOnline(PaymentRequest $r, string $shop = ''): array
    {
        $this->assertWhatsAppCustomer($r);
        $l = $this->paymentLink($r);
        $l['whatsapp'] = Growth::whatsAppLink($r->customer, $l['url'], $shop);

        return $l;
    }

    /** Failed payment recovery: naya link + WhatsApp message. */
    public function recoverPayment(PaymentRequest $r): array
    {
        $this->assertWhatsAppCustomer($r);
        $l = $this->paymentLink($r);
        $l['whatsapp'] = Growth::recoveryMessage($r->customer, $l['url']);

        return $l;
    }

    /**
     * Validate BEFORE paymentLink(): starting a checkout (and burning its
     * idempotency claim) for a customer we cannot message is wasted money
     * movement, and a null customer must be a clear validation error,
     * not a TypeError deep inside Growth.
     */
    private function assertWhatsAppCustomer(PaymentRequest $r): void
    {
        if ($r->customer === null || ! $r->customer->mobile) {
            throw new ValidationException('Customer mobile is required for WhatsApp link.', 'pakpay');
        }
    }

    public function subscriptionSchedule(int $a, string $e, int $c, string $s): array
    {
        return Growth::subscriptionSchedule($a, $e, $c, $s);
    }

    public function installments(int $t, int $m): array
    {
        return Growth::installments($t, $m);
    }

    public function splitPayment(int $t, array $p): array
    {
        return Growth::split($t, $p);
    }

    public function urduLabels(): array
    {
        return Growth::urduLabels();
    }

    /**
     * The optional WhatsApp Cloud API client (receipts + payment links).
     * A silent no-op returning false until pakpay.whatsapp is enabled and
     * configured with your Meta token + phone number id.
     */
    public function whatsapp(): WhatsAppClient
    {
        return $this->container->make(WhatsAppClient::class);
    }

    /**
     * Send a WhatsApp receipt for a paid result to a mobile number you
     * know (a PaymentResult does not carry one). Returns false — never
     * throws — when WhatsApp is off/unconfigured or the send fails, so it
     * is safe to call straight after fulfilling an order. For automatic
     * queued receipts, enable WhatsApp and put 'customer_mobile' in the
     * payment meta; see SendWhatsAppReceipt.
     */
    public function sendWhatsAppReceipt(PaymentResult $result, string $mobile, ?string $language = null): bool
    {
        if (! $result->isPaid()) {
            return false;
        }

        return $this->whatsapp()->sendReceipt(
            $mobile,
            (string) ($result->orderId ?? ''),
            (int) ($result->amount ?? 0),
            (string) ($result->gateway ?? ''),
            $language
        );
    }

    /**
     * Create a payment link and send it to the customer on WhatsApp.
     * The mobile comes from $mobile, else the request's customer. The
     * returned array is paymentLink()'s plus 'whatsapp_sent' — false when
     * no mobile is known or WhatsApp is off/unconfigured (the link itself
     * is still created and returned for you to share another way).
     *
     * @return array{url: string, transaction_id: string|null, gateway: string|null, order_id: string, whatsapp_sent: bool}
     */
    public function sendWhatsAppPaymentLink(PaymentRequest $request, ?string $mobile = null, string $shop = ''): array
    {
        $link = $this->paymentLink($request);

        $mobile = $mobile !== null && trim($mobile) !== ''
            ? $mobile
            : ($request->customer !== null ? $request->customer->mobile : null);

        $link['whatsapp_sent'] = $mobile !== null && $mobile !== ''
            ? $this->whatsapp()->sendPaymentLink($mobile, $link['url'], $request->amount, $shop)
            : false;

        return $link;
    }

    /**
     * Proxy: status inquiry on the default gateway.
     */
    public function status(string $txnId): PaymentStatus
    {
        return $this->gateway()->status($txnId);
    }
}
