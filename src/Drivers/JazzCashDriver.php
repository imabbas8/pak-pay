<?php

declare(strict_types=1);

namespace PakPay\PakPay\Drivers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Support\AutoSubmitForm;

/**
 * JazzCash (PSO) gateway driver.
 *
 * Supports:
 *  - Hosted Checkout (form-POST redirect, return hash verified)
 *  - Mobile Wallet REST API v2.0 (DoMWalletTransaction) direct charge
 *  - Transaction status inquiry
 *  - Refund
 *
 * Security: every payload is signed with an HMAC-SHA256 "secure hash" built
 * from the Integrity Salt and the alphabetically-sorted pp_* field values.
 * Incoming returns are verified with the same algorithm and a constant-time
 * comparison (hash_equals).
 *
 * @see https://sandbox.jazzcash.com.pk  // VERIFY field names + endpoints against the official Integration Guide.
 */
final class JazzCashDriver extends AbstractGatewayDriver
{
    /** JazzCash API version used in pp_Version. // VERIFY current version. */
    private const VERSION = '2.0';

    /** Success response code returned by JazzCash. */
    private const SUCCESS_CODE = '000';

    /** Default lifetime (minutes) of a transaction, via pp_TxnExpiryDateTime. */
    private const DEFAULT_TXN_EXPIRY_MINUTES = 60;

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'jazzcash';
    }

    public function capabilities(): array
    {
        return ['checkout', 'charge', 'verifyCallback', 'refund', 'status'];
    }

    /**
     * {@inheritDoc}
     *
     * JazzCash hosted checkout is a browser form POST, which a 302 redirect
     * cannot perform directly. We therefore stash the signed payload behind a
     * one-time token and redirect to the package's internal render route, which
     * emits a self-submitting POST form to the JazzCash hosted page.
     *
     * If you would rather render the form yourself, call {@see checkoutForm()}.
     */
    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->beginCheckout($request)->redirect;
    }

    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        $this->assertValidRequest($request);

        $fields = $this->hostedFields($request);
        $action = $this->endpoint('checkout');

        // A double-click / retry on the same order must not open a second
        // hosted session while the first redirect is still usable.
        $claim = $this->claimIdempotency(
            'checkout',
            $request->idempotencyKey ?? $request->orderId,
            $this->redirectTtl() * 60
        );

        try {
            // Short-lived server-side stash, so credentials never travel in a URL.
            $redirect = $this->hostedRedirect($action, $fields);
        } catch (\Throwable $e) {
            $this->releaseIdempotency($claim);
            throw $e;
        }

        return new CheckoutSession(
            redirect: $redirect,
            transactionId: $fields['pp_TxnRefNo'] ?? null,
            gateway: $this->name(),
            orderId: $request->orderId,
        );
    }

    /**
     * Render the auto-submitting hosted-checkout form HTML.
     *
     * Use this in a controller when you need to POST (not 302-redirect) the
     * customer to JazzCash, e.g. `return response($driver->checkoutForm($req));`.
     *
     * @return string Fully-formed HTML document that POSTs to JazzCash on load.
     */
    public function checkoutForm(PaymentRequest $request): string
    {
        $this->assertValidRequest($request);
        $this->claimCheckoutFields($request);

        return AutoSubmitForm::render(
            $this->endpoint('checkout'),
            $this->hostedFields($request),
            'Continue to JazzCash'
        );
    }

    /**
     * Build the signed hosted-checkout fields, honouring the
     * `hosted_send_password` security toggle (see config/pakpay.php).
     *
     * @return array<string, string>
     */
    private function hostedFields(PaymentRequest $request): array
    {
        $fields = $this->baseFields($request, txnType: 'MPAY');

        // Secure by default: the merchant password stays out of the browser-
        // rendered form unless the integration explicitly opts back in.
        if (! ($this->config['hosted_send_password'] ?? false)) {
            unset($fields['pp_Password']);
        }

        $fields['pp_SecureHash'] = $this->secureHash($fields);

        return $fields;
    }

    /**
     * {@inheritDoc}
     *
     * Direct mobile-wallet charge via DoMWalletTransaction. Requires the
     * customer's mobile number and the last 6 digits of their CNIC.
     */
    public function charge(PaymentRequest $request): PaymentResult
    {
        $this->assertValidRequest($request);

        $customer = $request->customer;

        if ($customer === null || $customer->mobile === null || $customer->mobile === '') {
            throw GatewayException::fromResponse($this->name(), 'A customer mobile number is required for a wallet charge.');
        }

        if ($customer->cnicLast6 === null || $customer->cnicLast6 === '') {
            throw GatewayException::fromResponse($this->name(), 'pp_CNIC (last 6 digits of CNIC) is required for a wallet charge.');
        }

        $fields = $this->baseFields($request, txnType: 'MWALLET');
        $fields['pp_MobileNumber'] = $customer->mobile;
        $fields['pp_CNIC'] = $customer->cnicLast6;
        $fields['pp_SecureHash'] = $this->secureHash($fields);

        // Claim before the gateway call: a repeat of this charge is refused
        // instead of debiting the wallet twice.
        $claim = $this->claimIdempotency('charge', $request->idempotencyKey ?? $request->orderId);

        $response = $this->gatewayCall(
            fn () => $this->http()->asJson()->acceptJson()->post($this->endpoint('wallet'), $fields),
            'wallet charge'
        );

        $data = $this->decodeResponse($response, flat: true);

        $code = (string) ($data['pp_ResponseCode'] ?? '');
        $success = $code === self::SUCCESS_CODE;

        $state = $this->mapState($code, (string) ($data['pp_Status'] ?? ''));
        if (in_array($state, [PaymentState::FAILED, PaymentState::CANCELLED], true)) {
            // Only a definitive decline is safe to retry. Unknown/pending
            // keeps the claim: retrying could debit the wallet twice.
            $this->releaseIdempotency($claim);
        }

        return new PaymentResult(
            gateway: $this->name(),
            success: $success,
            state: $state,
            transactionId: isset($data['pp_TxnRefNo']) ? (string) $data['pp_TxnRefNo'] : null,
            orderId: $request->orderId,
            // Only the amount the gateway itself reported; never echo the
            // requested amount back as if the gateway had confirmed it.
            amount: $this->parseIntegerAmount($data['pp_Amount'] ?? null),
            gatewayCode: $code !== '' ? $code : null,
            message: isset($data['pp_ResponseMessage']) ? (string) $data['pp_ResponseMessage'] : null,
            raw: $data,
            currency: $this->payloadCurrency($data, $request->currency),
        );
    }

    /**
     * {@inheritDoc}
     *
     * Verifies the secure hash on a JazzCash return/IPN payload using a
     * constant-time comparison before trusting any field.
     */
    public function verifyCallback(Request $request): PaymentResult
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();
        $this->assertFlatCallback($payload);

        $provided = isset($payload['pp_SecureHash']) ? (string) $payload['pp_SecureHash'] : '';

        if ($provided === '') {
            throw SignatureVerificationException::missing($this->name());
        }

        // Recompute over every field EXCEPT the hash itself.
        $fields = $payload;
        unset($fields['pp_SecureHash']);

        $expected = $this->secureHash($fields);

        // Constant-time comparison defeats timing attacks. JazzCash hashes are
        // upper-case hex; normalise both sides before comparing.
        if (! hash_equals(strtoupper($expected), strtoupper($provided))) {
            throw SignatureVerificationException::mismatch($this->name());
        }

        // A signed callback for a different merchant must never pay this shop.
        $merchant = (string) ($payload['pp_MerchantID'] ?? '');
        if ($merchant !== '' && ! hash_equals($this->requireConfig('merchant_id'), $merchant)) {
            throw SignatureVerificationException::mismatch($this->name());
        }

        $this->assertCallbackFresh($payload);
        $duplicate = $this->assertCallbackNotReplayed($provided);

        $code = (string) ($payload['pp_ResponseCode'] ?? '');
        $success = $code === self::SUCCESS_CODE;

        return new PaymentResult(
            gateway: $this->name(),
            success: $success,
            state: $this->mapState($code, (string) ($payload['pp_Status'] ?? '')),
            transactionId: isset($payload['pp_TxnRefNo']) ? (string) $payload['pp_TxnRefNo'] : null,
            orderId: isset($payload['pp_BillReference']) ? (string) $payload['pp_BillReference'] : null,
            amount: $this->parseIntegerAmount($payload['pp_Amount'] ?? null),
            gatewayCode: $code !== '' ? $code : null,
            message: isset($payload['pp_ResponseMessage']) ? (string) $payload['pp_ResponseMessage'] : null,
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

        $fields = [
            'pp_Version' => self::VERSION,
            'pp_TxnType' => 'REFUND',
            'pp_MerchantID' => $this->requireConfig('merchant_id'),
            'pp_Password' => $this->requireConfig('password'),
            'pp_TxnRefNo' => $txnId,
            'pp_Amount' => (string) $amount,
            'pp_TxnCurrency' => $this->config('currency', 'PKR') ?? 'PKR',
        ];
        $fields['pp_SecureHash'] = $this->secureHash($fields);

        $claim = $this->claimIdempotency('refund', $idempotencyKey ?? $txnId.':'.$amount);

        try {
            $this->assertRefundable($txnId, $amount);
        } catch (\Throwable $e) {
            // Nothing was refunded, so the claim must not block a later,
            // legitimate refund once the gateway confirms payment.
            $this->releaseIdempotency($claim);
            throw $e;
        }

        $response = $this->gatewayCall(fn () => $this->http()->asJson()->acceptJson()->post($this->endpoint('refund'), $fields), 'refund');
        $data = $this->decodeResponse($response, flat: true);

        $code = (string) ($data['pp_ResponseCode'] ?? '');
        $success = $code === self::SUCCESS_CODE;

        if (! $success) {
            $this->releaseIdempotency($claim);
        } else {
            $this->recordRefund($txnId, $amount);
        }

        return new RefundResult(
            gateway: $this->name(),
            success: $success,
            transactionId: $txnId,
            refundId: isset($data['pp_RetreivalReferenceNo']) ? (string) $data['pp_RetreivalReferenceNo'] : null,
            amount: $amount,
            gatewayCode: $code !== '' ? $code : null,
            message: isset($data['pp_ResponseMessage']) ? (string) $data['pp_ResponseMessage'] : null,
            raw: $data,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $txnId): PaymentStatus
    {
        $this->assertTransactionId($txnId);

        $fields = [
            'pp_Version' => self::VERSION,
            'pp_TxnType' => 'INQUIRY',
            'pp_MerchantID' => $this->requireConfig('merchant_id'),
            'pp_Password' => $this->requireConfig('password'),
            'pp_TxnRefNo' => $txnId,
        ];
        $fields['pp_SecureHash'] = $this->secureHash($fields);

        $response = $this->gatewayCall(fn () => $this->http()->asJson()->acceptJson()->post($this->endpoint('status'), $fields), 'status inquiry', retryable: true);
        $data = $this->decodeResponse($response, flat: true);

        $code = (string) ($data['pp_ResponseCode'] ?? '');

        return new PaymentStatus(
            gateway: $this->name(),
            state: $this->mapState($code, (string) ($data['pp_Status'] ?? '')),
            transactionId: $txnId,
            amount: $this->parseIntegerAmount($data['pp_Amount'] ?? null),
            gatewayCode: $code !== '' ? $code : null,
            message: isset($data['pp_ResponseMessage']) ? (string) $data['pp_ResponseMessage'] : null,
            raw: $data,
            currency: $this->payloadCurrency($data),
        );
    }

    /**
     * Build the common pp_* fields shared by checkout/charge requests.
     *
     * @param  string  $txnType  The pp_TxnType (e.g. "MPAY", "MWALLET").
     * @return array<string, string>
     */
    private function baseFields(PaymentRequest $request, string $txnType): array
    {
        $now = $this->karachiNow();
        // How long the customer has to complete the payment.
        // VERIFY the allowed window with the JazzCash docs before widening it.
        $expiry = $now->modify('+'.$this->txnExpiryMinutes().' minutes');

        $fields = array_filter([
            'pp_Version' => self::VERSION,
            'pp_TxnType' => $txnType,
            'pp_Language' => $this->config('language', 'EN') ?? 'EN',
            'pp_MerchantID' => $this->requireConfig('merchant_id'),
            // SECURITY: in the hosted (MPAY) flow this value is rendered into a
            // browser form and is therefore visible in the page source. JazzCash
            // historically requires pp_Password in the hosted form; // VERIFY
            // whether the current Hosted Checkout still needs it and, if not,
            // drop it from checkout() so the merchant password is never exposed.
            'pp_Password' => $this->requireConfig('password'),
            'pp_TxnRefNo' => 'T'.$now->format('YmdHis').Str::upper(Str::random(6)),
            'pp_Amount' => (string) $request->amount, // paisa, no decimals
            'pp_TxnCurrency' => $request->currency,
            'pp_TxnDateTime' => $now->format('YmdHis'),
            'pp_TxnExpiryDateTime' => $expiry->format('YmdHis'),
            'pp_BillReference' => $request->orderId,
            'pp_Description' => $request->description ?? ('Order '.$request->orderId),
            'pp_ReturnURL' => $request->returnUrl ?? $this->requireConfig('return_url'),
        ], static fn ($value): bool => $value !== '');

        // Merchant meta travels in JazzCash custom fields ppmpf_1..5.
        $i = 1;
        foreach ($request->meta as $value) {
            if ($i > 5) {
                break;
            }
            if (is_scalar($value)) {
                $fields['ppmpf_'.$i] = (string) $value;
                $i++;
            }
        }

        return $fields;
    }

    /**
     * Compute the JazzCash HMAC-SHA256 secure hash.
     *
     * Algorithm (// VERIFY against the official Integration Guide):
     *  1. Take all non-empty fields whose key starts with "pp_" or "ppmpf_",
     *     excluding pp_SecureHash itself.
     *  2. Sort them by key (ascending).
     *  3. Join the VALUES with "&", prefixed by the Integrity Salt and "&".
     *  4. HMAC-SHA256 the result, keyed by the Integrity Salt; return upper-hex.
     *
     * @param  array<string, mixed>  $fields
     */
    public function secureHash(array $fields): string
    {
        $salt = $this->requireConfig('integrity_salt');

        $values = $this->signableString(
            $fields,
            ['pp_SecureHash'],
            static fn (string $key): bool => str_starts_with($key, 'pp_') || str_starts_with($key, 'ppmpf_'),
        );

        return $this->hmac($salt.'&'.$values, $salt);
    }

    /**
     * How long (in minutes) a hosted/wallet transaction stays payable.
     */
    private function txnExpiryMinutes(): int
    {
        $minutes = (int) ($this->config['txn_expiry_minutes'] ?? self::DEFAULT_TXN_EXPIRY_MINUTES);

        return $minutes > 0 ? $minutes : self::DEFAULT_TXN_EXPIRY_MINUTES;
    }

    /**
     * Map a JazzCash response/status code to a normalised PaymentState.
     */
    private function mapState(string $code, string $status): string
    {
        if ($code === self::SUCCESS_CODE) {
            return PaymentState::PAID;
        }

        $state = $this->mapCommonState($status);

        // An unmapped code is UNKNOWN, never FAILED: calling it failed
        // invites a retry that can debit twice. Reconcile with status().
        return $state;
    }
}
