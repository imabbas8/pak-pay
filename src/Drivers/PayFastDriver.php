<?php

declare(strict_types=1);

namespace PakPay\PakPay\Drivers;

use Illuminate\Http\Client\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Support\Money;

/**
 * PayFast (Pakistan) driver — hosted checkout + API status/refund/void.
 *
 * Hosted flow (documented): POST /token for an access token, then POST the
 * signed form (SIGNATURE = md5(merchant_id:merchant_name:amount:basket_id))
 * to the PayFast checkout URL. The secured key never leaves the server; only
 * the short-lived access token travels in the form.
 *
 * API flow: Bearer token, GET /transaction/{id}, POST
 * /transaction/refund/{id}, POST /transaction/void/{id}. Codes: 00/79
 * success, 001 pending, 002 timeout.
 *
 * @see https://premierpayfast.com/developers/
 */
final class PayFastDriver extends AbstractGatewayDriver
{
    public function name(): string
    {
        return 'payfast';
    }

    public function capabilities(): array
    {
        return ['checkout', 'verifyCallback', 'refund', 'status', 'void'];
    }

    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->beginCheckout($request)->redirect;
    }

    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        $this->assertValidRequest($request);
        $claim = $this->claimIdempotency('checkout', $request->idempotencyKey ?? $request->orderId, $this->redirectTtl() * 60);
        try {
            $fields = $this->withCheckoutClaimHeld(fn () => $this->checkoutFields($request));
            $action = $this->endpoint('checkout');
            $redirect = $this->hostedRedirect($action, $fields);
        } catch (\Throwable $e) {
            $this->releaseIdempotency($claim);
            throw $e;
        }

        return new CheckoutSession(redirect: $redirect, transactionId: $request->orderId, gateway: $this->name(), orderId: $request->orderId);
    }

    /** @return array<string, string> */
    public function checkoutFields(PaymentRequest $request): array
    {
        $this->assertValidRequest($request);
        $this->claimCheckoutFields($request);
        $merchantId = $this->requireConfig('merchant_id');
        $merchantName = $this->requireConfig('merchant_name');
        $amount = $request->amountAsDecimal();

        return array_filter([
            'MERCHANT_ID' => $merchantId,
            'MERCHANT_NAME' => $merchantName,
            'TOKEN' => $this->accessToken($request),
            'PROCCODE' => '00',
            'TXNAMT' => $amount,
            'CUSTOMER_MOBILE_NO' => $request->customer?->mobile,
            'CUSTOMER_EMAIL_ADDRESS' => $request->customer?->email,
            'SIGNATURE' => md5($merchantId.':'.$merchantName.':'.$amount.':'.$request->orderId),
            'VERSION' => 'PAKPAY-1.0',
            'TXNDESC' => $request->description ?? ('Order '.$request->orderId),
            'SUCCESS_URL' => urlencode($request->returnUrl ?? $this->requireConfig('return_url')),
            'FAILURE_URL' => urlencode($request->cancelUrl ?? $this->config('cancel_url') ?? $request->returnUrl ?? $this->requireConfig('return_url')),
            'BASKET_ID' => $request->orderId,
            'ORDER_DATE' => $this->karachiNow()->format('Y-m-d H:i:s'),
            'CHECKOUT_URL' => urlencode($this->ipnUrl($request)),
            'CURRENCY_CODE' => $request->currency,
        ], static fn ($v): bool => $v !== null && $v !== '');
    }

    public function verifyCallback(Request $request): PaymentResult
    {
        $payload = $request->all();
        $this->assertFlatCallback($payload);
        $provided = (string) ($payload['SIGNATURE'] ?? $request->header('X-PayFast-Signature', ''));

        if ($provided === '') {
            throw SignatureVerificationException::missing($this->name());
        }

        $amount = (string) ($payload['TXNAMT'] ?? $payload['txnamt'] ?? '');
        $basketId = (string) ($payload['BASKET_ID'] ?? $payload['basket_id'] ?? '');
        $expected = md5($this->requireConfig('merchant_id').':'.$this->requireConfig('merchant_name').':'.$amount.':'.$basketId);

        if (! hash_equals(strtolower($expected), strtolower($provided))) {
            throw SignatureVerificationException::mismatch($this->name());
        }

        $code = (string) ($payload['code'] ?? $payload['status_code'] ?? $payload['PROCCODE'] ?? '');
        $state = $this->mapCode($code);
        $transactionId = isset($payload['transaction_id']) && (string) $payload['transaction_id'] !== ''
            ? (string) $payload['transaction_id']
            : null;
        $message = isset($payload['message']) ? (string) $payload['message'] : null;

        // Important: the callback signature above covers only merchant,
        // amount and basket fields. It does not authenticate the status
        // code, so a callback on its own must never be trusted as proof of
        // payment. Treat it as a notification and confirm the transaction
        // through the authenticated status API before reporting a state.
        // Confirmation runs before the replay claim, so a failed
        // confirmation does not burn the callback for a genuine retry.
        if (! filter_var($this->config['callback_confirm_status'] ?? true, FILTER_VALIDATE_BOOLEAN)
            && $this->isProduction()) {
            // The PayFast signature has no secret in it; without status
            // confirmation anyone can forge a paid callback in production.
            throw GatewayException::fromResponse($this->name(),
                'PAYFAST_CALLBACK_CONFIRM_STATUS=false is not allowed in production: '
                .'the callback signature alone does not authenticate payment.');
        }

        if (filter_var($this->config['callback_confirm_status'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            if ($transactionId === null) {
                $state = PaymentState::UNKNOWN;
                $message = 'PayFast callback could not be confirmed, transaction_id is missing.';
            } else {
                $confirmed = $this->status($transactionId);
                $confirmedBasket = $confirmed->raw['basket_id'] ?? $confirmed->raw['BASKET_ID'] ?? null;

                // Fail closed: a confirmed PAID state is only trusted when
                // the status response also proves basket + amount. Missing
                // fields must not let someone else's paid txn pay this order.
                if ($confirmed->isPaid() && ($confirmedBasket === null || $basketId === ''
                    || (string) $confirmedBasket !== $basketId)) {
                    throw SignatureVerificationException::mismatch($this->name());
                }

                if ($confirmed->isPaid() && ($confirmed->amount === null || $amount === ''
                    || $confirmed->amount !== Money::decimalToPaisa($amount))) {
                    throw SignatureVerificationException::mismatch($this->name());
                }

                $state = $confirmed->state;
                $code = $confirmed->gatewayCode ?? $code;
                $message = $confirmed->message ?? $message;
            }
        }

        $this->assertCallbackFresh($payload);
        // Replay key includes txn + confirmed state: the signature alone is
        // identical for pending/failed/paid, so a forged or pending callback
        // must not burn the genuine paid IPN that follows it.
        $duplicate = $this->assertCallbackNotReplayed(
            $provided.':'.($transactionId ?? '').':'.$state
        );

        return new PaymentResult(
            gateway: $this->name(),
            success: PaymentState::isSuccessful($state),
            state: $state,
            transactionId: $transactionId ?? ($basketId !== '' ? $basketId : null),
            orderId: $basketId !== '' ? $basketId : null,
            amount: $amount !== '' ? Money::decimalToPaisa($amount) : null,
            gatewayCode: $code !== '' ? $code : null,
            message: $message,
            raw: $payload,
            duplicate: $duplicate,
            currency: $this->payloadCurrency($payload),
        );
    }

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
        $response = $this->apiCall('POST', '/transaction/refund/'.urlencode($txnId), [
            'txnamt' => Money::paisaToDecimal($amount),
            'refund_reason' => 'Customer request',
            'customer_ip' => $this->config('customer_ip', '127.0.0.1'),
        ], 'refund');
        $data = $this->decodeResponse($response);
        $code = (string) ($data['code'] ?? $data['status_code'] ?? '');
        $success = in_array($code, ['00', '79'], true);

        if (! $success && $code !== '002' && $code !== '') {
            // Definitive decline: safe to retry. 002/unknown may still have
            // refunded, so the claim stays and a retry is refused.
            $this->releaseIdempotency($claim);
        } elseif ($success) {
            $this->recordRefund($txnId, $amount);
        }

        return new RefundResult(
            gateway: $this->name(), success: $success, transactionId: $txnId,
            refundId: isset($data['transaction_id']) ? (string) $data['transaction_id'] : null,
            amount: $amount, gatewayCode: $code !== '' ? $code : null,
            message: isset($data['message']) ? (string) $data['message'] : null, raw: $data,
        );
    }

    public function status(string $txnId): PaymentStatus
    {
        $this->assertTransactionId($txnId);
        $response = $this->apiCall('GET', '/transaction/'.urlencode($txnId), [], 'status inquiry', retryable: true);
        $data = $this->decodeResponse($response);
        $code = (string) ($data['code'] ?? $data['status_code'] ?? '');

        return new PaymentStatus(
            gateway: $this->name(), state: $this->mapCode($code), transactionId: $txnId,
            amount: isset($data['txnamt']) ? Money::decimalToPaisa((string) $data['txnamt']) : null,
            gatewayCode: $code !== '' ? $code : null,
            message: isset($data['status_msg']) ? (string) $data['status_msg'] : (isset($data['message']) ? (string) $data['message'] : null),
            raw: $data, currency: $this->payloadCurrency($data),
        );
    }

    public function void(string $txnId, ?string $idempotencyKey = null): PaymentStatus
    {
        $this->assertTransactionId($txnId);
        $claim = $this->claimIdempotency('void', $idempotencyKey ?? $txnId);
        $response = $this->apiCall('POST', '/transaction/void/'.urlencode($txnId), [], 'void');
        $data = $this->decodeResponse($response);
        $code = (string) ($data['code'] ?? $data['status_code'] ?? '');
        $success = in_array($code, ['00', '79'], true);

        if (! $success && $code !== '002' && $code !== '') {
            $this->releaseIdempotency($claim);
        }

        return new PaymentStatus(
            gateway: $this->name(),
            state: $success ? PaymentState::CANCELLED : $this->mapCode($code),
            transactionId: $txnId, gatewayCode: $code !== '' ? $code : null,
            message: isset($data['message']) ? (string) $data['message'] : null, raw: $data,
        );
    }

    private function ipnUrl(PaymentRequest $request): string
    {
        $url = $this->config('ipn_url') ?? $request->returnUrl ?? $this->requireConfig('return_url');
        $this->assertSafeUrl($url, 'ipn_url');

        return $url;
    }

    private function mapCode(string $code): string
    {
        return match ($code) {
            '00', '79' => PaymentState::PAID,
            '001' => PaymentState::PENDING,
            default => $code === '' || $code === '002' ? PaymentState::UNKNOWN : PaymentState::FAILED,
        };
    }

    private function accessToken(?PaymentRequest $request = null): string
    {
        $response = $this->gatewayCall(fn () => $this->http()->asForm()->acceptJson()->post(
            $this->endpoint('api').'/token',
            array_filter([
                'merchant_id' => $this->requireConfig('merchant_id'),
                'secured_key' => $this->requireConfig('secured_key'),
                'grant_type' => 'client_credentials',
                'customer_ip' => $this->config('customer_ip', '127.0.0.1'),
                'basket_id' => $request?->orderId,
                'txnamt' => $request?->amountAsDecimal(),
                'currency_code' => $request !== null ? $request->currency : 'PKR',
            ], static fn ($v): bool => $v !== null)
            // Fetching a token moves no money, so it is safe to retry even
            // when the call it unlocks (refund/void) must not be retried.
        ), 'PayFast access token', retryable: true);

        $data = $this->decodeResponse($response);
        $token = $data['token'] ?? $data['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw GatewayException::fromResponse($this->name(), 'PayFast token response did not contain a token.');
        }

        return $token;
    }

    /** @param array<string, mixed> $params */
    private function apiCall(string $method, string $path, array $params, string $action, bool $retryable = false): Response
    {
        $token = $this->accessToken();

        return $this->gatewayCall(fn () => $method === 'GET'
            ? $this->http()->withToken($token)->acceptJson()->get($this->endpoint('api').$path, $params)
            : $this->http()->withToken($token)->asForm()->acceptJson()->post($this->endpoint('api').$path, $params),
            $action, $retryable);
    }
}
