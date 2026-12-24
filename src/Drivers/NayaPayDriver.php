<?php

declare(strict_types=1);

namespace PakPay\PakPay\Drivers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Exceptions\UnsupportedFlowException;

/**
 * NayaPay (Arc) gateway driver — hosted checkout / redirect (embed) only.
 *
 * The direct card API is intentionally NOT implemented because it requires the
 * merchant to be PCI-DSS compliant. Only the non-PCI hosted redirect flow and
 * its signed return callback are supported.
 *
 * Security: the return callback is verified with an HMAC-SHA256 signature over
 * the sorted non-empty fields, compared in constant time (hash_equals).
 *
 * @see https://nayapay.com  // VERIFY Arc endpoints, field names + signing against onboarding docs.
 */
final class NayaPayDriver extends AbstractGatewayDriver
{
    /** Field carrying the signature on the return payload. // VERIFY. */
    private const SIGNATURE_FIELD = 'signature';

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'nayapay';
    }

    public function capabilities(): array
    {
        return ['checkout', 'verifyCallback', 'status'];
    }

    /**
     * {@inheritDoc}
     *
     * Builds the signed hosted-checkout fields and redirects through the
     * package render route (self-submitting POST form to NayaPay).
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
            $fields = $this->withCheckoutClaimHeld(fn () => $this->checkoutFields($request));
            $action = $this->endpoint('checkout');
            $redirect = $this->hostedRedirect($action, $fields);
        } catch (\Throwable $e) {
            $this->releaseIdempotency($claim);
            throw $e;
        }

        return new CheckoutSession(
            redirect: $redirect,
            transactionId: $fields['order_id'] ?? $request->orderId,
            gateway: $this->name(),
            orderId: $request->orderId,
        );
    }

    /**
     * Build the signed hosted-checkout fields.
     *
     * @return array<string, string>
     */
    public function checkoutFields(PaymentRequest $request): array
    {
        $this->assertValidRequest($request);
        $this->claimCheckoutFields($request);
        // VERIFY exact field names with the NayaPay Arc integration guide.
        $fields = array_filter([
            'merchant_id' => $this->requireConfig('merchant_id'),
            'order_id' => $request->orderId,
            'amount' => (string) $request->amount,
            'currency' => $request->currency,
            'description' => $request->description ?? ('Order '.$request->orderId),
            'return_url' => $request->returnUrl ?? $this->requireConfig('return_url'),
        ], static fn ($v): bool => $v !== '');

        $fields[self::SIGNATURE_FIELD] = $this->computeSignature($fields);

        return $fields;
    }

    /**
     * {@inheritDoc}
     *
     * Direct card capture requires PCI compliance and is not supported.
     */
    public function charge(PaymentRequest $request): PaymentResult
    {
        throw UnsupportedFlowException::make($this->name(), 'charge');
    }

    /**
     * {@inheritDoc}
     *
     * Verifies the NayaPay return signature with a constant-time comparison.
     */
    public function verifyCallback(Request $request): PaymentResult
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();
        $this->assertFlatCallback($payload);

        $provided = isset($payload[self::SIGNATURE_FIELD]) ? (string) $payload[self::SIGNATURE_FIELD] : '';

        if ($provided === '') {
            throw SignatureVerificationException::missing($this->name());
        }

        $fields = $payload;
        unset($fields[self::SIGNATURE_FIELD]);

        $expected = $this->computeSignature($fields);

        if (! hash_equals(strtoupper($expected), strtoupper($provided))) {
            throw SignatureVerificationException::mismatch($this->name());
        }

        $this->assertCallbackFresh($payload);
        $duplicate = $this->assertCallbackNotReplayed($provided);

        $statusValue = (string) ($payload['status'] ?? $payload['transaction_status'] ?? '');
        $state = $this->mapState($statusValue);

        return new PaymentResult(
            gateway: $this->name(),
            success: PaymentState::isSuccessful($state),
            state: $state,
            transactionId: isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : null,
            orderId: isset($payload['order_id']) ? (string) $payload['order_id'] : null,
            amount: $this->parseIntegerAmount($payload['amount'] ?? null),
            gatewayCode: $statusValue !== '' ? $statusValue : null,
            message: isset($payload['message']) ? (string) $payload['message'] : null,
            raw: $payload,
            duplicate: $duplicate,
            currency: $this->payloadCurrency($payload),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $txnId): PaymentStatus
    {
        $this->assertTransactionId($txnId);

        $response = $this->gatewayCall(fn () => $this->http()->withHeaders(['Authorization' => 'Bearer '.$this->requireConfig('api_key')])
            ->acceptJson()
            ->get($this->endpoint('status'), ['order_id' => $txnId]), 'status inquiry', retryable: true);

        if (! $response->successful()) {
            throw GatewayException::fromResponse($this->name(), 'Status inquiry failed.', (string) $response->status());
        }

        $data = (array) $response->json();
        $statusValue = (string) ($data['status'] ?? '');

        return new PaymentStatus(
            gateway: $this->name(),
            state: $this->mapState($statusValue),
            transactionId: $txnId,
            amount: $this->parseIntegerAmount($data['amount'] ?? null),
            gatewayCode: $statusValue !== '' ? $statusValue : null,
            message: isset($data['message']) ? (string) $data['message'] : null,
            raw: $data,
            currency: $this->payloadCurrency($data),
        );
    }

    /**
     * Compute the HMAC-SHA256 signature over the sorted non-empty fields.
     *
     * The signed message is built from "key=value" pairs (not values alone) so
     * that field boundaries are unambiguous: values-only concatenation lets
     * {a:"x", b:"y&z"} and {a:"x&y", b:"z"} hash identically. Both signing
     * (outbound checkout) and verifying (inbound callback) go through this
     * method, so the two stay symmetric.
     *
     * // VERIFY the exact signing scheme with the NayaPay Arc docs and align
     * this construction with what NayaPay expects and sends.
     *
     * @param  array<string, mixed>  $fields
     */
    public function computeSignature(array $fields): string
    {
        return $this->hmac(
            $this->signablePairs($fields, [self::SIGNATURE_FIELD]),
            $this->requireConfig('hash_key')
        );
    }

    /**
     * Map a NayaPay status string to a normalised PaymentState.
     */
    private function mapState(string $value): string
    {
        // NayaPay uses the common vocabulary verbatim.
        return $this->mapCommonState($value);
    }
}
