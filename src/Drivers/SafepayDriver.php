<?php

declare(strict_types=1);

namespace PakPay\PakPay\Drivers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Exceptions\UnsupportedFlowException;
use PakPay\PakPay\Support\ClaimStore;

/**
 * Safepay (PSP) gateway driver — Advanced Checkout (REST) + Smart Button.
 *
 * Flow:
 *  1. Obtain a passport (time-based) token at /client/passport/v1/token.
 *     The token is valid ~1 hour; it is cached and regenerated on a 401.
 *  2. Initialise an order/payment session via the Order API.
 *  3. Redirect the customer to the hosted checkout (or hand the tracker to the
 *     drop-in Smart Payment Button via {@see smartButtonData()}).
 *
 * Security: webhooks are verified with an HMAC-SHA512 signature over the raw
 * request body, compared in constant time (hash_equals).
 *
 * @see https://apidocs.getsafepay.com Order /order/payments/v3/, passport
 *      /client/passport/v1/token, reporter /reporter/api/v1/payments/{tracker},
 *      webhook HMAC-SHA512 in X-SFPY-SIGNATURE.
 */
final class SafepayDriver extends AbstractGatewayDriver
{
    /** Webhook signature header (documented). */
    private const SIGNATURE_HEADER = 'X-SFPY-Signature';

    /** Optional webhook timestamp header used for replay protection. // VERIFY. */
    private const TIMESTAMP_HEADER = 'X-SFPY-Timestamp';

    /** Max age (seconds) of a webhook before it is stale (when a timestamp is sent). */
    private const REPLAY_WINDOW = 300;

    /** How long (seconds) each seen signature is remembered, to reject duplicates. */
    private const DEDUP_TTL = 86400;

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'safepay';
    }

    public function capabilities(): array
    {
        return ['checkout', 'smartButton', 'verifyCallback', 'refund', 'status'];
    }

    /**
     * {@inheritDoc}
     *
     * Initialises an order and redirects to the hosted Safepay checkout.
     */
    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->beginCheckout($request)->redirect;
    }

    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        $this->assertValidRequest($request);

        $claim = $this->claimIdempotency(
            'checkout',
            $request->idempotencyKey ?? $request->orderId,
            $this->redirectTtl() * 60
        );

        try {
            $tracker = $this->initOrder($request);
        } catch (\Throwable $e) {
            $this->releaseIdempotency($claim);
            throw $e;
        }

        $params = http_build_query(array_filter([
            'tracker' => $tracker,
            'tbt' => $this->passportToken(),
            'environment' => $this->endpoint('environment'),
            'source' => 'hosted',
            'redirect_url' => $request->returnUrl ?? $this->config('return_url'),
            'cancel_url' => $request->cancelUrl ?? $this->config('cancel_url'),
            'order_id' => $request->orderId,
        ], static fn ($v): bool => $v !== null && $v !== ''));

        // Stash the full Safepay URL (it carries the passport token) behind
        // our one-time redirect token, so tbt never appears in the URL we
        // hand out, log, or store against the order.
        $stashToken = (string) Str::uuid();
        Cache::put('pakpay:redirect:'.$stashToken, [
            'redirect_url' => $this->endpoint('checkout').'?'.$params,
            'gateway' => $this->name(),
        ], now()->addMinutes($this->redirectTtl()));
        $routeName = config('pakpay.route.name', 'pakpay.redirect');
        $routeName = is_string($routeName) && trim($routeName) !== '' ? trim($routeName) : 'pakpay.redirect';

        return new CheckoutSession(
            redirect: new RedirectResponse(route($routeName, ['token' => $stashToken])),
            transactionId: $tracker,
            gateway: $this->name(),
            orderId: $request->orderId,
        );
    }

    /**
     * Data required by the drop-in Smart Payment Button (JS) on the frontend.
     *
     * @return array<string, string|null>
     */
    public function smartButtonData(PaymentRequest $request): array
    {
        $this->assertValidRequest($request);

        $claim = $this->claimIdempotency(
            'checkout',
            $request->idempotencyKey ?? $request->orderId,
            $this->redirectTtl() * 60
        );

        try {
            $tracker = $this->initOrder($request);
        } catch (\Throwable $e) {
            $this->releaseIdempotency($claim);
            throw $e;
        }

        return [
            'environment' => $this->endpoint('environment'),
            'clientKey' => $this->requireConfig('client_key'),
            'tracker' => $tracker,
            'orderId' => $request->orderId,
            'amount' => (string) $request->amount,
            'currency' => $request->currency,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * Safepay does not accept raw card data on the merchant server (PCI).
     */
    public function charge(PaymentRequest $request): PaymentResult
    {
        throw UnsupportedFlowException::make($this->name(), 'charge');
    }

    /**
     * {@inheritDoc}
     *
     * Verifies a Safepay webhook: HMAC-SHA512 over the raw body, constant-time
     * comparison, plus a timestamp replay window when the header is present.
     */
    public function verifyCallback(Request $request): PaymentResult
    {
        $raw = $request->getContent();
        $provided = (string) $request->header(self::SIGNATURE_HEADER, '');

        if ($provided === '') {
            throw SignatureVerificationException::missing($this->name());
        }

        $expected = $this->computeWebhookSignature($raw);

        if (! hash_equals($expected, $provided)) {
            throw SignatureVerificationException::mismatch($this->name());
        }

        $duplicate = $this->assertNotReplayed($request, $provided);

        /** @var array<string, mixed> $payload */
        $payload = json_decode($raw, true) ?: [];

        $statusValue = (string) (Arr::get($payload, 'data.state')
            ?? Arr::get($payload, 'data.status')
            ?? '');

        // The tracker state is the source of truth. A stray success flag
        // must never override it (success=true on a TRACKER_FAILED event
        // is not a paid payment); the flag / event type is only a
        // fallback when no mappable state was sent.
        if ($statusValue === '' || $this->mapState($statusValue) === PaymentState::UNKNOWN) {
            $type = (string) (Arr::get($payload, 'type') ?? '');
            if (Arr::get($payload, 'data.success') === true || $type === 'payment.succeeded') {
                $statusValue = 'TRACKER_ENDED';
            } elseif (Arr::get($payload, 'data.success') === false || $type === 'payment.failed') {
                $statusValue = 'TRACKER_FAILED';
            } elseif ($statusValue === '') {
                $statusValue = $type;
            }
        }

        $state = $this->mapState($statusValue);

        return new PaymentResult(
            gateway: $this->name(),
            success: PaymentState::isSuccessful($state),
            state: $state,
            transactionId: (string) (Arr::get($payload, 'data.tracker') ?? Arr::get($payload, 'data.token') ?? '') ?: null,
            orderId: Arr::get($payload, 'data.order_id') !== null ? (string) Arr::get($payload, 'data.order_id') : null,
            amount: $this->parseIntegerAmount(Arr::get($payload, 'data.amount')),
            gatewayCode: $statusValue !== '' ? $statusValue : null,
            message: Arr::get($payload, 'data.message') !== null ? (string) Arr::get($payload, 'data.message') : null,
            raw: $payload,
            duplicate: $duplicate,
            currency: $this->payloadCurrency($payload),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function refund(string $txnId, int $amount, ?string $idempotencyKey = null): RefundResult
    {
        // Serialise refunds per transaction so concurrent partial refunds
        // cannot both pass the cumulative cap against the same ledger.
        $lock = $this->claimRefundLock($txnId);
        try {
            return $this->refundInner($txnId, $amount, $idempotencyKey);
        } finally {
            $this->releaseRefundLock($lock);
        }
    }

    private function refundInner(string $txnId, int $amount, ?string $idempotencyKey = null): RefundResult
    {
        $this->assertRefundInput($txnId, $amount);

        $claim = $this->claimIdempotency('refund', $idempotencyKey ?? $txnId.':'.$amount);

        try {
            $this->assertRefundable($txnId, $amount);
        } catch (\Throwable $e) {
            $this->releaseIdempotency($claim);
            throw $e;
        }

        $response = $this->gatewayCall(fn () => $this->http()
            ->withHeaders(['X-SFPY-MERCHANT-SECRET' => $this->requireConfig('secret_key')])
            ->acceptJson()
            ->asJson()
            ->post($this->apiUrl($this->path('refund')), [
                'tracker' => $txnId,
                'amount' => $amount,
            ]), 'refund');

        if (! $response->successful()) {
            // 4xx = gateway refused the request, safe to retry. 5xx may
            // still have created the refund, so the claim stays.
            if ($response->status() < 500) {
                $this->releaseIdempotency($claim);
            }
            throw GatewayException::fromResponse($this->name(), 'Refund request failed.', (string) $response->status());
        }

        $data = (array) $response->json();

        // A 2xx means Safepay accepted the refund request; if the body also
        // carries a state, honour it — an accepted-but-rejected refund is not
        // a success, and reporting it as one would strand the customer.
        $stateValue = (string) (Arr::get($data, 'data.state') ?? Arr::get($data, 'data.status') ?? '');
        $state = $stateValue === '' ? null : $this->mapState($stateValue);
        // Only a definite refunded/paid state (or a 2xx with no state at
        // all) is a success. Unknown/pending/processing is NOT success:
        // the money has not been confirmed back yet.
        $success = $state === null
            || $state === PaymentState::REFUNDED
            || $state === PaymentState::PAID;

        if ($success) {
            $this->recordRefund($txnId, $amount);
        }
        if ($state === PaymentState::FAILED || $state === PaymentState::CANCELLED) {
            // Definitive refusal: safe to retry. Unknown/pending keeps the
            // claim, because the refund may still land.
            $this->releaseIdempotency($claim);
        }

        return new RefundResult(
            gateway: $this->name(),
            success: $success,
            transactionId: $txnId,
            refundId: Arr::get($data, 'data.refund_id') !== null ? (string) Arr::get($data, 'data.refund_id') : null,
            amount: $this->parseIntegerAmount(Arr::get($data, 'data.amount')) ?? $amount,
            gatewayCode: $stateValue !== '' ? $stateValue : (string) $response->status(),
            message: Arr::get($data, 'data.message') !== null ? (string) Arr::get($data, 'data.message') : null,
            raw: $data,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $txnId): PaymentStatus
    {
        $this->assertTransactionId($txnId);

        $response = $this->gatewayCall(fn () => $this->http()
            ->withHeaders(['X-SFPY-MERCHANT-SECRET' => $this->requireConfig('secret_key')])
            ->acceptJson()
            ->get($this->apiUrl($this->path('status').rawurlencode($txnId))), 'status inquiry', retryable: true);

        if (! $response->successful()) {
            throw GatewayException::fromResponse($this->name(), 'Status inquiry failed.', (string) $response->status());
        }

        $data = (array) $response->json();
        $statusValue = (string) (Arr::get($data, 'data.tracker.state')
            ?? Arr::get($data, 'data.state') ?? Arr::get($data, 'data.status') ?? '');

        return new PaymentStatus(
            gateway: $this->name(),
            state: $this->mapState($statusValue),
            transactionId: $txnId,
            amount: $this->parseIntegerAmount(
                Arr::get($data, 'data.purchase_totals.quote_amount.amount')
                ?? Arr::get($data, 'data.tracker.purchase_totals.quote_amount.amount')
                ?? Arr::get($data, 'data.amount')
            ),
            gatewayCode: $statusValue !== '' ? $statusValue : null,
            message: Arr::get($data, 'data.message') !== null ? (string) Arr::get($data, 'data.message') : null,
            raw: $data,
        );
    }

    /**
     * Compute the expected webhook signature for a raw request body.
     */
    public function computeWebhookSignature(string $rawBody): string
    {
        return hash_hmac('sha512', $rawBody, $this->requireConfig('webhook_secret'));
    }

    /**
     * Initialise an order and return its tracker/beacon.
     *
     * @throws GatewayException On a failed order init.
     */
    private function initOrder(PaymentRequest $request): string
    {
        // Documented flow: POST /order/payments/v3/ with the merchant secret
        // header; amount is in the lowest denomination (paisa).
        $response = $this->gatewayCall(fn () => $this->http()
            ->withHeaders(['X-SFPY-MERCHANT-SECRET' => $this->requireConfig('secret_key')])
            ->acceptJson()
            ->asJson()
            ->post($this->apiUrl($this->path('order')), [
                'merchant_api_key' => $this->requireConfig('client_key'),
                'intent' => $this->config('intent', 'CYBERSOURCE'),
                'mode' => 'payment',
                'entry_mode' => 'raw',
                'currency' => $request->currency,
                'amount' => $request->amount,
                'metadata' => array_merge($request->meta, ['order_id' => $request->orderId]),
            ]), 'Safepay order session');

        if (! $response->successful()) {
            throw GatewayException::fromResponse($this->name(), 'Order initialisation failed.', (string) $response->status());
        }

        $data = (array) $response->json();
        $tracker = Arr::get($data, 'data.tracker.token')
            ?? Arr::get($data, 'data.tracker')
            ?? Arr::get($data, 'data.token');

        if (! is_string($tracker) || $tracker === '') {
            throw GatewayException::fromResponse($this->name(), 'Order init response did not contain a tracker.');
        }

        return $tracker;
    }

    /**
     * Cache keys are scoped to this merchant account, so two Safepay
     * merchants (or a key rotation) never share a passport token or a
     * webhook dedup record. The secret itself is never stored in the key.
     */
    /**
     * Obtain (and cache) the passport token. Valid ~1 hour.
     *
     * @param  bool  $force  Skip the cache and request a fresh token.
     *
     * @throws GatewayException If a token cannot be obtained.
     */
    private function passportToken(bool $force = false): string
    {
        $key = 'pakpay:safepay:passport:'.$this->endpoint('environment').':'.$this->merchantFingerprint();

        if (! $force) {
            $cached = Cache::get($key);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        // One token fetch at a time per merchant: concurrent checkouts wait
        // for the first fetch instead of stampeding the passport endpoint.
        return Cache::lock($key.':lock', 10)->block(5, function () use ($key, $force): string {
            if (! $force) {
                $cached = Cache::get($key);
                if (is_string($cached) && $cached !== '') {
                    return $cached;
                }
            }

            return $this->fetchPassportToken($key);
        });
    }

    private function fetchPassportToken(string $key): string
    {
        $response = $this->gatewayCall(fn () => $this->http()->withHeaders(['X-SFPY-Merchant-Secret' => $this->requireConfig('secret_key')])
            ->acceptJson()
            ->asJson()
            ->post($this->apiUrl($this->path('passport')), []), 'passport token');

        if (! $response->successful()) {
            throw GatewayException::fromResponse($this->name(), 'Failed to obtain passport token.', (string) $response->status());
        }

        $json = (array) $response->json();
        $token = is_string($json['data'] ?? null) ? $json['data'] : (Arr::get($json, 'data.token') ?? Arr::get($json, 'token'));

        if (! is_string($token) || $token === '') {
            throw GatewayException::fromResponse($this->name(), 'Passport response did not contain a token.');
        }

        // Cache for 55 minutes (token lives ~60), leaving headroom.
        Cache::put($key, $token, now()->addMinutes(55));

        return $token;
    }

    /**
     * Reject replayed webhooks.
     *
     * Two independent defences, neither of which depends on the timestamp
     * header being covered by the signature:
     *
     *  1. **Single-use signature.** A valid HMAC is unique per event body, so
     *     each one is recorded and any duplicate delivery is rejected. This
     *     blocks a captured-and-resent webhook even when NO timestamp header is
     *     present (that case previously skipped replay protection entirely) and
     *     even when the timestamp is rewritten, since it is not signed.
     *  2. **Freshness window.** When a timestamp IS provided, anything older
     *     than the replay window is rejected before the signature is recorded.
     *
     * Note the trade-off of (1): a genuine gateway *retry* of a delivery your
     * app failed to process is also a duplicate, and will be rejected while the
     * signature is remembered. Handle the webhook idempotently and reconcile
     * against the gateway with status() rather than relying on retries; lower
     * `safepay.webhook_dedup_ttl` if you need the retry window back sooner.
     *
     * @throws SignatureVerificationException
     */
    private function assertNotReplayed(Request $request, string $signature): bool
    {
        $ts = $request->header(self::TIMESTAMP_HEADER);

        if ($ts !== null && $ts !== '') {
            $age = abs(time() - (int) $ts);

            if ($age > self::REPLAY_WINDOW) {
                throw SignatureVerificationException::replayDetected($this->name());
            }
        }

        // Cache::add is an atomic check-and-set: it returns false when the key
        // already exists, i.e. this exact signature has been delivered before.
        // Atomicity matters — two concurrent deliveries of the same webhook
        // must not both pass a read-then-write check.
        if ($this->dedupTtl() <= 0) {
            // Dedup disabled by config: gateway retries are accepted again.
            // The merchant must then make fulfilment idempotent themselves.
            return false;
        }

        // Normalised like the other drivers: hex case must not bypass dedup.
        $key = 'pakpay:safepay:webhook:'.$this->merchantFingerprint()
            .':'.hash('sha256', strtolower(trim($signature)));

        if (ClaimStore::add($key, $this->dedupTtl())) {
            return false;
        }

        // Duplicate delivery: acknowledge it flagged as duplicate (gateway
        // stops retrying, handler must not fulfil twice) unless strict
        // rejection is configured. A stale timestamp above always throws.
        if (! config('pakpay.callback_duplicate_ack', true)) {
            throw SignatureVerificationException::replayDetected($this->name());
        }

        return true;
    }

    /**
     * How long (in seconds) a delivered webhook signature is remembered.
     */
    private function dedupTtl(): int
    {
        return (int) ($this->config['webhook_dedup_ttl'] ?? config('pakpay.callback_replay_ttl', self::DEDUP_TTL));
    }

    /**
     * Build a full API URL for the current environment.
     */
    private function apiUrl(string $path): string
    {
        return rtrim($this->endpoint('api'), '/').$path;
    }

    /**
     * Resolve a configured API sub-path.
     */
    private function path(string $key): string
    {
        $path = $this->config['paths'][$key] ?? null;

        if (! is_string($path) || $path === '') {
            throw GatewayException::missingConfig($this->name(), "paths.{$key}");
        }

        return $path;
    }

    /**
     * Map a Safepay state/event string to a normalised PaymentState.
     */
    private function mapState(string $value): string
    {
        // Safepay prefixes its tracker events ("TRACKER_COMPLETED"); strip that
        // and the rest is the vocabulary every driver shares.
        $value = strtolower(trim($value));

        if (str_starts_with($value, 'tracker_')) {
            $value = substr($value, strlen('tracker_'));
        }

        $value = match ($value) {
            'ended', 'completed' => 'paid',
            'started', 'created' => 'pending',
            default => $value,
        };

        return $this->mapCommonState($value);
    }
}
