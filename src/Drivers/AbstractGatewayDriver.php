<?php

declare(strict_types=1);

namespace PakPay\PakPay\Drivers;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Exceptions\UnsupportedFlowException;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Support\CapabilityNames;
use PakPay\PakPay\Support\ClaimStore;

/**
 * Shared functionality for concrete gateway drivers.
 *
 * Every flow defaults to throwing {@see UnsupportedFlowException}; a concrete
 * driver overrides only the flows it actually supports. This guarantees the
 * package never silently fakes an unsupported flow.
 *
 * The protected helpers below carry the plumbing every gateway needs — config
 * lookup, endpoint resolution, JSON decoding, HMAC signing and the one-time
 * hosted-redirect stash — so a concrete driver holds only what is genuinely
 * specific to its gateway.
 */
abstract class AbstractGatewayDriver implements GatewayDriver
{
    /** Cache key prefix for a one-time hosted-redirect payload. */
    protected const REDIRECT_CACHE_PREFIX = 'pakpay:redirect:';

    /** Fallback lifetime (minutes) of a stashed redirect payload. */
    protected const DEFAULT_REDIRECT_TTL = 10;

    private bool $checkoutClaimHeld = false;

    /**
     * @param  array<string, mixed>  $config  The resolved config for this gateway.
     * @param  string  $mode  "sandbox" or "production".
     */
    public function __construct(
        protected array $config,
        protected string $mode = 'sandbox',
    ) {
        if (! in_array($mode, ['sandbox', 'production'], true)) {
            throw GatewayException::fromResponse(
                'pakpay',
                "Invalid PAKPAY_MODE [{$mode}]: use 'sandbox' or 'production'. Refusing to guess, "
                .'because guessing sandbox in production (or the reverse) loses real payments.'
            );
        }
    }

    /**
     * The stable key used to identify this gateway (e.g. "jazzcash").
     */
    abstract public function name(): string;

    /**
     * Capabilities this gateway supports, e.g. ['checkout', 'charge', 'refund'].
     * Drivers override with their real list; check with supports() instead of
     * catching UnsupportedFlowException. The base driver supports nothing,
     * because every flow it provides throws UnsupportedFlowException, so a
     * scaffold or custom driver must declare only the flows it implements.
     *
     * @return list<string>
     */
    public function capabilities(): array
    {
        return [];
    }

    public function supports(string $capability): bool
    {
        // Snake_case aliases (verify_callback, smart_button) work too;
        // capabilities() keeps listing the canonical names.
        return in_array(CapabilityNames::normalise($capability), $this->capabilities(), true);
    }

    /**
     * Start hosted checkout and return the session (redirect + transaction
     * id/tracker) so the payment can be stored and reconciled with status().
     * Gateways that know their transaction id up front override this.
     */
    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        return new CheckoutSession(
            redirect: $this->checkout($request),
            transactionId: null,
            gateway: $this->name(),
            orderId: $request->orderId,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function checkout(PaymentRequest $request): RedirectResponse
    {
        throw UnsupportedFlowException::make($this->name(), 'checkout');
    }

    /**
     * {@inheritDoc}
     */
    public function charge(PaymentRequest $request): PaymentResult
    {
        throw UnsupportedFlowException::make($this->name(), 'charge');
    }

    /**
     * {@inheritDoc}
     */
    public function verifyCallback(Request $request): PaymentResult
    {
        throw UnsupportedFlowException::make($this->name(), 'verifyCallback');
    }

    /**
     * {@inheritDoc}
     */
    public function refund(string $txnId, int $amount): RefundResult
    {
        $this->assertRefundInput($txnId, $amount);
        throw UnsupportedFlowException::make($this->name(), 'refund');
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $txnId): PaymentStatus
    {
        $this->assertTransactionId($txnId);
        throw UnsupportedFlowException::make($this->name(), 'status');
    }

    /**
     * Validate a payment request against this gateway before any money moves:
     * supported currency and an https return URL in production.
     */
    protected function assertValidRequest(PaymentRequest $request): void
    {
        $supported = $this->config['supported_currencies']
            ?? config('pakpay.supported_currencies', ['PKR']);

        $supported = array_map(
            static fn ($c): string => strtoupper(trim((string) $c)),
            is_array($supported) ? $supported : ['PKR']
        );

        if (! in_array($request->currency, $supported, true)) {
            throw GatewayException::fromResponse(
                $this->name(),
                "Currency [{$request->currency}] is not supported by this gateway. Supported: "
                .implode(', ', $supported).'.'
            );
        }

        foreach (['return_url', 'cancel_url'] as $key) {
            $url = $key === 'return_url'
                ? ($request->returnUrl ?? $this->config('return_url'))
                : ($request->cancelUrl ?? $this->config('cancel_url'));

            if ($url !== null && $url !== '') {
                $this->assertSafeUrl($url, $key);
            }
        }
    }

    protected function assertRefundInput(string $txnId, int $amount): void
    {
        $this->assertTransactionId($txnId);

        if ($amount <= 0) {
            throw new ValidationException('Refund amount must be a positive integer in paisa.');
        }
    }

    protected function assertTransactionId(string $txnId): void
    {
        if (trim($txnId) === '') {
            throw new ValidationException('Transaction id must not be empty.');
        }
    }

    /**
     * An https URL, or http only for a local development host in sandbox.
     */
    protected function assertSafeUrl(string $url, string $label): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test');

        if ($host === '' || $scheme === 'https') {
            if ($host !== '') {
                return;
            }
        }

        if ($scheme === 'http' && $isLocal && ! $this->isProduction()) {
            return;
        }

        throw GatewayException::fromResponse(
            $this->name(),
            "Unsafe {$label}: gateway URLs must use https"
            .($this->isProduction() ? ' in production.' : ' (http is only allowed for localhost in sandbox).')
        );
    }

    /**
     * A pre-configured HTTP client: every gateway call gets the configured
     * timeout instead of hanging a checkout forever.
     */
    protected function http(): PendingRequest
    {
        $timeout = (int) config('pakpay.http_timeout', 30);
        $connect = (int) config('pakpay.http_connect_timeout', 10);

        // withOptions() instead of connectTimeout(): the latter only exists
        // on Laravel 9+, this package still supports Laravel 8.
        // withoutRedirecting: a gateway API call must never silently follow
        // a 3xx to another host with our credentials/headers attached; a
        // redirect response is surfaced to the caller as-is instead.
        return Http::timeout($timeout > 0 ? $timeout : 30)
            ->withoutRedirecting()
            ->withOptions(['connect_timeout' => $connect > 0 ? $connect : 10]);
    }

    /**
     * Run a gateway HTTP call, turning a network failure into a clear
     * network_error instead of a raw connection exception. The outcome of a
     * money-moving call that timed out is UNKNOWN — reconcile with status()
     * before retrying. Safe (read-only) calls may retry with backoff and
     * honour a 429 Retry-After within a small cap.
     *
     * @param  callable(): HttpResponse  $call
     */
    protected function gatewayCall(callable $call, string $action, bool $retryable = false): HttpResponse
    {
        $retries = $retryable ? max(0, (int) config('pakpay.http_retries', 2)) : 0;
        $attempt = 0;

        while (true) {
            try {
                $response = $call();
            } catch (ConnectionException $e) {
                if ($attempt < $retries) {
                    $attempt++;
                    usleep(200_000 * $attempt);

                    continue;
                }

                throw GatewayException::fromResponse(
                    $this->name(),
                    "network_error: could not reach the gateway for {$action}. "
                    .'The outcome is unknown — check status() before retrying so the customer is not charged twice.',
                    'network_error'
                );
            }

            if ($response->status() === 429 && $attempt < $retries) {
                $attempt++;
                $retryAfter = (int) $response->header('Retry-After');
                usleep(min(max($retryAfter, 0), 5) * 1_000_000 ?: 200_000 * $attempt);

                continue;
            }

            return $response;
        }
    }

    /**
     * Reject a callback payload carrying array/object field values: gateways
     * send flat scalars, and an array signature field must be a signature
     * error, not a crash or a silently-ignored field.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function assertFlatCallback(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_array($value) || is_object($value)) {
                throw SignatureVerificationException::mismatch($this->name());
            }
        }
    }

    /**
     * Claim an idempotency key for a money-moving action.
     *
     * The first call wins an atomic Cache::add; a repeat with the same key
     * (the PaymentRequest idempotency key, or the order id when none was
     * given) is refused before it can reach the gateway and move money a
     * second time. Returns the cache key so the caller can release the
     * claim when the gateway definitively failed the attempt (a decline is
     * safe to retry; an unknown outcome is not, so exceptions keep it).
     *
     * This is a best-effort guard, not a guarantee: a flushed cache or a
     * second server with its own cache cannot see the claim. The durable
     * protection is a unique constraint on the order in your own database.
     * Set pakpay.idempotency_ttl to 0 to disable the guard entirely.
     *
     * @throws DuplicatePaymentException On a repeat claim.
     */
    protected function claimIdempotency(string $action, string $key, ?int $ttlSeconds = null): string
    {
        $configured = (int) config('pakpay.idempotency_ttl', 86400);

        if ($configured <= 0) {
            return '';
        }

        $ttl = $ttlSeconds ?? $configured;

        $cacheKey = 'pakpay:idempotency:'.$this->name().':'.$this->merchantFingerprint().':'.$action.':'.hash('sha256', $key);

        if (! ClaimStore::add($cacheKey, $ttl)) {
            throw DuplicatePaymentException::make($this->name(), $action);
        }

        return $cacheKey;
    }

    /**
     * Release an idempotency claim after a definitive gateway failure, so
     * the customer can safely try again.
     */
    protected function releaseIdempotency(string $cacheKey): void
    {
        if ($cacheKey !== '') {
            ClaimStore::forget($cacheKey);
        }
    }

    /**
     * Record a signed callback signature; report whether it is a duplicate.
     *
     * A valid signature is unique per payload, so recording it makes every
     * callback single-use. Gateways re-deliver IPN/webhooks until they get a
     * 200, so by default a re-delivery is NOT thrown: it returns true and the
     * driver flags PaymentResult::$duplicate, letting your handler
     * acknowledge (200) without fulfilling twice. Set
     * pakpay.callback_duplicate_ack to false to restore strict rejection
     * (SignatureVerificationException) instead.
     *
     * @return bool True when this signature was already delivered once.
     *
     * @throws SignatureVerificationException On a duplicate when ack is off.
     */
    protected function assertCallbackNotReplayed(string $signature): bool
    {
        $ttl = (int) config('pakpay.callback_replay_ttl', 86400);

        if ($ttl <= 0) {
            return false;
        }

        // Normalise case/whitespace: gateways compare hex signatures
        // case-insensitively, so the replay record must too — otherwise
        // re-delivering the same callback in lower case bypasses dedup.
        $key = 'pakpay:callback:'.$this->name().':'.$this->merchantFingerprint()
            .':'.hash('sha256', strtolower(trim($signature)));

        if (ClaimStore::add($key, $ttl)) {
            return false;
        }

        if (! config('pakpay.callback_duplicate_ack', true)) {
            throw SignatureVerificationException::replayDetected($this->name());
        }

        return true;
    }

    /**
     * Non-reversible fingerprint of this merchant's credentials, so cache
     * guards (idempotency, callback replay) are isolated per merchant:
     * two shops on one gateway may reuse the same order/txn ids without
     * blocking each other. The secret itself never enters a cache key.
     */
    protected function merchantFingerprint(): string
    {
        $parts = [];
        foreach ($this->config as $key => $value) {
            if (is_string($value) && $value !== ''
                // Identity only, never secrets: rotating a password/salt must
                // not reset idempotency, replay or refund-ledger guards.
                && preg_match('/^(merchant_id|merchant_name|store_id|client_key|account_num)$/', (string) $key)) {
                $parts[(string) $key] = $value;
            }
        }
        ksort($parts);

        return $parts === [] ? 'default' : substr(hash('sha256', json_encode($parts) ?: ''), 0, 32);
    }

    /**
     * Reconcile before refunding: an IPN/callback is a notification, not
     * proof. If it never arrived (or arrived twice, or after checkout
     * closed), the gateway's own status is the source of truth — refund
     * only a transaction the gateway confirms PAID, for no more than it
     * captured. Unknown/pending/failed/refunded states are refused here,
     * before any money-moving refund call reaches the gateway.
     */
    protected function assertRefundable(string $txnId, int $amount): PaymentStatus
    {
        $status = $this->status($txnId);

        if ($status->transactionId !== $txnId) {
            throw GatewayException::fromResponse($this->name(),
                "Refund refused: gateway status answered for a different transaction than [{$txnId}].");
        }

        if (! $status->isPaid()) {
            throw GatewayException::fromResponse($this->name(),
                "Refund refused: gateway reports transaction [{$txnId}] as [{$status->state}], not paid. "
                .'Reconcile with status() once it is paid; a missing IPN alone is not proof of payment.');
        }

        // Paid without a captured amount cannot be capped: neither the
        // over-amount check nor the cumulative ledger below could run,
        // so a wrong refund would reach the gateway unchecked. Refuse
        // here; reconcile again once status reports the amount.
        if ($status->amount === null || $status->amount <= 0) {
            throw GatewayException::fromResponse($this->name(),
                "Refund refused: gateway status for transaction [{$txnId}] reports paid but no captured amount, "
                .'so the refund cannot be checked against what was captured.');
        }

        if ($amount > $status->amount) {
            throw GatewayException::fromResponse($this->name(),
                "Refund refused: {$amount} paisa exceeds the captured {$status->amount} paisa for transaction [{$txnId}].");
        }
        // Cumulative cap: partial refunds together must never exceed captured.
        $already = ClaimStore::getInt($this->refundLedgerKey($txnId));
        if ($already + $amount > $status->amount) {
            throw GatewayException::fromResponse($this->name(),
                "Refund refused: {$already} paisa already refunded of {$status->amount} captured for transaction [{$txnId}]; {$amount} more would exceed it.");
        }

        return $status;
    }

    /**
     * Per-transaction refund lock: two concurrent partial refunds must not
     * both pass the cumulative cap check against the same ledger value.
     * Returns lock key to release, or throws DuplicatePaymentException.
     */
    protected function claimRefundLock(string $txnId): string
    {
        $key = 'pakpay:refund-lock:'.$this->name().':'.$this->merchantFingerprint().':'.hash('sha256', $txnId);
        if (! ClaimStore::add($key, 120)) {
            throw DuplicatePaymentException::make($this->name(), 'refund');
        }

        return $key;
    }

    protected function releaseRefundLock(string $key): void
    {
        ClaimStore::forget($key);
    }

    private function refundLedgerKey(string $txnId): string
    {
        return 'pakpay:refunded:'.$this->name().':'.$this->merchantFingerprint().':'.hash('sha256', $txnId);
    }

    /** Record a confirmed refund in the cumulative ledger. */
    protected function recordRefund(string $txnId, int $amount): void
    {
        $ttl = (int) config('pakpay.refund_ledger_ttl', 31536000);
        if ($ttl > 0 && $amount > 0) {
            ClaimStore::incrementInt($this->refundLedgerKey($txnId), $amount, $ttl);
        }
    }

    /** Claim checkout idempotency for direct checkoutFields()/checkoutForm() use. */
    protected function claimCheckoutFields(PaymentRequest $request): void
    {
        if ($this->checkoutClaimHeld) {
            return;
        }
        $this->claimIdempotency('checkout', $request->idempotencyKey ?? $request->orderId, $this->redirectTtl() * 60);
    }

    /** Run $fn with the checkout claim already held by beginCheckout(). */
    protected function withCheckoutClaimHeld(callable $fn): mixed
    {
        $this->checkoutClaimHeld = true;
        try {
            return $fn();
        } finally {
            $this->checkoutClaimHeld = false;
        }
    }

    /** Reject stale callbacks when pakpay.callback_max_age is set and a timestamp is present. @param array<string,mixed> $payload */
    protected function assertCallbackFresh(array $payload): void
    {
        try {
            $max = (int) config('pakpay.callback_max_age', 0);
        } catch (\Throwable) {
            return;
        }
        if ($max <= 0) {
            return;
        }
        foreach (['timestamp', 'Timestamp', 'pp_TxnDateTime', 'ORDER_DATE', 'created_at'] as $k) {
            $v = $payload[$k] ?? null;
            if (! is_scalar($v) || (string) $v === '') {
                continue;
            }
            $ts = self::parseCallbackTimestamp((string) $v);
            if ($ts !== false && $ts > 0 && abs(time() - $ts) > $max) {
                throw SignatureVerificationException::replayDetected($this->name());
            }

            return;
        }
    }

    /** Parse gateway timestamps: unix, unix-ms, YmdHis (Karachi), or date string. */
    private static function parseCallbackTimestamp(string $v): int|false
    {
        $v = trim($v);
        if (preg_match('/^\d{14}$/', $v) === 1) {
            $dt = \DateTimeImmutable::createFromFormat('YmdHis', $v, new \DateTimeZone('Asia/Karachi'));

            return $dt === false ? false : $dt->getTimestamp();
        }
        if (is_numeric($v)) {
            $n = (int) $v;

            return $n > 9999999999 ? intdiv($n, 1000) : $n;
        }
        $dt = date_create_immutable($v, new \DateTimeZone('Asia/Karachi'));

        return $dt === false ? false : $dt->getTimestamp();
    }

    /** Currency reported by gateway payload, if any. @param array<string,mixed> $payload */
    protected function payloadCurrency(array $payload, ?string $fallback = 'PKR'): ?string
    {
        foreach (['currency', 'Currency', 'CURRENCY_CODE', 'currency_code', 'pp_TxnCurrency', 'data.currency'] as $k) {
            $v = Arr::get($payload, $k);
            if (is_string($v) && preg_match('/^[A-Za-z]{3}$/', trim($v))) {
                return strtoupper(trim($v));
            }
        }

        return $fallback;
    }

    /**
     * Strictly parse a gateway-reported integer amount (paisa).
     *
     * A plain (int) cast truncates "15000.99" to 15000 and turns "abc"
     * into 0 — both silently wrong money. Only a non-negative integer
     * (int, or digit string within a sane bound) is accepted; anything
     * else is unknown (null), never a guessed amount.
     */
    protected function parseIntegerAmount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1
            && strlen(ltrim(trim($value), '0')) <= 15) {
            return (int) trim($value);
        }

        return null;
    }

    /**
     * The current time in Pakistan, whatever timezone the server runs in.
     * Gateway transaction timestamps and expiries are Pakistan wall-clock
     * values; a UTC server must not send a time five hours behind.
     */
    protected function karachiNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi'));
    }

    /**
     * Whether the driver is running against production endpoints.
     */
    protected function isProduction(): bool
    {
        return $this->mode === 'production';
    }

    /**
     * Resolve the endpoint URL for the current mode.
     *
     * @param  string  $key  The endpoint key (e.g. "checkout", "wallet").
     *
     * @throws GatewayException If the endpoint is not configured.
     */
    protected function endpoint(string $key): string
    {
        $env = $this->isProduction() ? 'production' : 'sandbox';
        $url = $this->config['endpoints'][$env][$key] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::missingConfig($this->name(), "endpoints.{$env}.{$key}");
        }

        // Some "endpoints" are plain environment names (Safepay), not URLs.
        if (str_contains($url, '://')) {
            $this->assertSafeUrl($url, "endpoint {$key}");
        }

        return $url;
    }

    /**
     * Fetch a required config value or throw if it is missing/empty.
     *
     * @throws GatewayException If the value is missing or empty.
     */
    protected function requireConfig(string $key): string
    {
        $value = $this->config[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw GatewayException::missingConfig($this->name(), $key);
        }

        $value = trim($value);
        if ($this->isProduction()
            && preg_match('/secret|password|salt|hash_key|secured_key|webhook/i', $key) === 1
            && strlen($value) < 8) {
            throw GatewayException::fromResponse($this->name(),
                "Config [{$key}] is too weak for production (minimum 8 characters).");
        }

        return $value;
    }

    /**
     * Fetch an optional config value with a fallback default.
     */
    protected function config(string $key, ?string $default = null): ?string
    {
        $value = $this->config[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    /**
     * Stash a signed hosted-checkout payload behind a one-time token and
     * redirect to the package render route, which POSTs it to the gateway.
     *
     * Keeping the payload server-side means no credential or signature ever
     * travels inside the redirect URL, where it would end up in browser
     * history, proxy logs and Referer headers.
     *
     * @param  string  $action  The hosted-checkout URL to POST to.
     * @param  array<string, string>  $fields  The signed form fields.
     */
    protected function hostedRedirect(string $action, array $fields): RedirectResponse
    {
        $token = (string) Str::uuid();

        Cache::put(self::REDIRECT_CACHE_PREFIX.$token, [
            'action' => $action,
            'fields' => $fields,
            'gateway' => $this->name(),
        ], now()->addMinutes($this->redirectTtl()));

        $routeName = config('pakpay.route.name', 'pakpay.redirect');
        $routeName = is_string($routeName) && trim($routeName) !== '' ? trim($routeName) : 'pakpay.redirect';

        return new RedirectResponse(route($routeName, ['token' => $token]));
    }

    /**
     * How long (in minutes) a stashed redirect payload stays valid.
     */
    protected function redirectTtl(): int
    {
        $ttl = (int) config('pakpay.redirect_ttl', self::DEFAULT_REDIRECT_TTL);

        return $ttl > 0 ? $ttl : self::DEFAULT_REDIRECT_TTL;
    }

    /**
     * Build the canonical string from the field VALUES alone, ordered by field
     * name and joined with "&".
     *
     * Only use this where the gateway documents that exact construction (as
     * JazzCash does). Prefer {@see signablePairs()} otherwise: values-only
     * concatenation cannot tell field boundaries apart, so
     * `{a: "x", b: "y&z"}` and `{a: "x&y", b: "z"}` hash identically.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $exclude  Field names to drop (e.g. the signature itself).
     * @param  callable(string): bool|null  $keyFilter  Optional predicate a field name must satisfy.
     */
    protected function signableString(array $fields, array $exclude = [], ?callable $keyFilter = null): string
    {
        return implode('&', array_values($this->canonicalFields($fields, $exclude, $keyFilter)));
    }

    /**
     * Build the canonical string from "key=value" pairs, ordered by field name
     * and joined with "&" — the unambiguous construction, because the field
     * name is part of the signed message.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $exclude  Field names to drop (e.g. the signature itself).
     * @param  callable(string): bool|null  $keyFilter  Optional predicate a field name must satisfy.
     */
    protected function signablePairs(array $fields, array $exclude = [], ?callable $keyFilter = null): string
    {
        $pairs = [];

        foreach ($this->canonicalFields($fields, $exclude, $keyFilter) as $name => $value) {
            $pairs[] = $name.'='.$value;
        }

        return implode('&', $pairs);
    }

    /**
     * Normalise a payload into the fields that take part in a signature:
     * scalar, non-empty, not excluded, sorted by name.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $exclude
     * @param  callable(string): bool|null  $keyFilter
     * @return array<string, string>
     */
    private function canonicalFields(array $fields, array $exclude = [], ?callable $keyFilter = null): array
    {
        $signable = [];

        foreach ($fields as $key => $value) {
            $key = (string) $key;

            if (in_array($key, $exclude, true)) {
                continue;
            }

            if ($keyFilter !== null && ! $keyFilter($key)) {
                continue;
            }

            if (is_array($value) || is_object($value)) {
                continue;
            }

            $value = (string) $value;

            if ($value === '') {
                continue;
            }

            $signable[$key] = $value;
        }

        ksort($signable);

        return $signable;
    }

    /**
     * Map the status vocabulary the gateways share onto a PaymentState.
     *
     * Every gateway spells its states differently but most of the words repeat,
     * so the shared mapping lives here and a driver only handles what is truly
     * its own (a response code, or a "TRACKER_" style prefix).
     */
    protected function mapCommonState(string $value): string
    {
        return match (str_replace([' ', '-'], '_', strtolower(trim($value)))) {
            'paid', 'completed', 'complete', 'success', 'successful', 'succeeded' => PaymentState::PAID,
            'pending', 'in_progress', 'inprogress', 'initiated', 'created', 'requires_action' => PaymentState::PENDING,
            'processing' => PaymentState::PROCESSING,
            'failed', 'failure', 'declined', 'rejected', 'error' => PaymentState::FAILED,
            'cancelled', 'canceled', 'voided' => PaymentState::CANCELLED,
            'refunded', 'reversed' => PaymentState::REFUNDED,
            default => PaymentState::UNKNOWN,
        };
    }

    /**
     * HMAC-SHA256 a message and return upper-case hex, the form in which every
     * gateway in this package exchanges signatures.
     */
    protected function hmac(string $message, string $key): string
    {
        return strtoupper(hash_hmac('sha256', $message, $key));
    }

    /**
     * Decode a JSON gateway response body into an array.
     *
     * @return array<string, mixed>
     *
     * @throws GatewayException If the body is not valid JSON.
     */
    protected function decode(string $body, ?int $status = null): array
    {
        /** @var mixed $data */
        $data = json_decode($body, true);

        if (! is_array($data)) {
            // A gateway that returns HTML here is almost always an error page or
            // a maintenance window; carrying the status makes that debuggable.
            throw GatewayException::fromResponse(
                $this->name(),
                'Unexpected non-JSON response from gateway.',
                $status !== null ? (string) $status : null
            );
        }

        return $data;
    }

    /**
     * Decode a gateway HTTP response, reporting its status code on failure.
     *
     * @return array<string, mixed>
     *
     * @throws GatewayException If the body is not valid JSON.
     */
    protected function decodeResponse(HttpResponse $response, bool $flat = false): array
    {
        if ($response->status() >= 400) {
            // An HTTP error is a gateway/transport failure, never a payment
            // result: reporting it as "payment failed" would lie to the
            // customer and could hide a charge that actually went through.
            $data = json_decode($response->body(), true);
            $message = is_array($data)
                ? (string) ($data['message'] ?? $data['responseDesc'] ?? $data['pp_ResponseMessage'] ?? 'Gateway returned an HTTP error.')
                : 'Gateway returned an HTTP error.';

            throw GatewayException::fromResponse(
                $this->name(),
                $message,
                $response->status() === 429 ? 'rate_limited' : (string) $response->status()
            );
        }

        $data = $this->decode($response->body(), $response->status());

        if ($flat) {
            foreach ($data as $key => $value) {
                if (is_array($value) || is_object($value)) {
                    throw GatewayException::fromResponse(
                        $this->name(),
                        "Unexpected gateway response: field [{$key}] should be a scalar value."
                    );
                }
            }
        }

        return $data;
    }
}
