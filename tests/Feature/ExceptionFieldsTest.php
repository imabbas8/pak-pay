<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\PaymentMismatchException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Exceptions\UnsupportedFlowException;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Facades\PakPay;
use Illuminate\Support\Facades\Http;

it('populates gateway and a stable code on signature exceptions', function (): void {
    $mismatch = SignatureVerificationException::mismatch('jazzcash');
    $missing = SignatureVerificationException::missing('safepay');
    $replay = SignatureVerificationException::replayDetected('payfast');

    expect($mismatch->gateway())->toBe('jazzcash')
        ->and($mismatch->errorCode())->toBe('signature_mismatch')
        ->and($mismatch->httpStatus())->toBeNull()
        ->and($missing->gateway())->toBe('safepay')
        ->and($missing->errorCode())->toBe('signature_missing')
        ->and($replay->gateway())->toBe('payfast')
        ->and($replay->errorCode())->toBe('signature_replay');
});

it('populates gateway, code and flow on unsupported flow exceptions', function (): void {
    $e = UnsupportedFlowException::make('safepay', 'charge');

    expect($e->gateway())->toBe('safepay')
        ->and($e->errorCode())->toBe('unsupported_flow')
        ->and($e->flow())->toBe('charge')
        ->and($e->httpStatus())->toBeNull();
});

it('names the real gateway when the manager refuses a flow', function (): void {
    // The default gateway in tests is jazzcash, which has no smart button.
    try {
        PakPay::smartButtonData(new PaymentRequest(amount: 10000, orderId: 'O-SB'));
        $this->fail('No exception thrown.');
    } catch (UnsupportedFlowException $e) {
        expect($e->gateway())->toBe('jazzcash')
            ->and($e->errorCode())->toBe('unsupported_flow')
            ->and($e->flow())->toBe('smartButtonData');
    }
});

it('populates gateway, code and action on duplicate payment exceptions', function (): void {
    $e = DuplicatePaymentException::make('jazzcash', 'refund');

    expect($e->gateway())->toBe('jazzcash')
        ->and($e->errorCode())->toBe('duplicate_payment')
        ->and($e->action())->toBe('refund')
        ->and($e->httpStatus())->toBeNull();
});

it('carries the expected and actual values on a payment mismatch', function (): void {
    $result = new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        orderId: 'ORDER-2',
        amount: 10000,
        gateway: 'jazzcash',
    );

    try {
        $result->assertMatches('ORDER-1', 15000);
        $this->fail('No exception thrown.');
    } catch (PaymentMismatchException $e) {
        expect($e->gateway())->toBe('jazzcash')
            ->and($e->errorCode())->toBe('payment_mismatch')
            ->and($e->expectedOrderId())->toBe('ORDER-1')
            ->and($e->actualOrderId())->toBe('ORDER-2')
            ->and($e->expectedAmount())->toBe(15000)
            ->and($e->actualAmount())->toBe(10000);
    }
});

it('keeps missing mismatch values null instead of inventing them', function (): void {
    $e = PaymentMismatchException::make('ORDER-1', null, 15000, null);

    expect($e->gateway())->toBeNull()
        ->and($e->errorCode())->toBe('payment_mismatch')
        ->and($e->expectedOrderId())->toBe('ORDER-1')
        ->and($e->actualOrderId())->toBeNull()
        ->and($e->expectedAmount())->toBe(15000)
        ->and($e->actualAmount())->toBeNull();
});

it('defaults validation errors to a stable code', function (): void {
    $e = new ValidationException('Amount must be positive.');

    expect($e->errorCode())->toBe('validation_error')
        ->and($e->gateway())->toBeNull();
});

it('does not report a gateway response code as an HTTP status', function (): void {
    foreach (['000', '0014', '99', '600', '12345'] as $code) {
        $e = GatewayException::fromResponse('easypaisa', 'Declined.', $code);

        expect($e->gateway())->toBe('easypaisa')
            ->and($e->errorCode())->toBe($code)
            ->and($e->httpStatus())->toBeNull();
    }
});

it('still reports a plausible HTTP status passed as the code', function (): void {
    $e = GatewayException::fromResponse('jazzcash', 'Boom.', '502');

    expect($e->errorCode())->toBe('502')
        ->and($e->httpStatus())->toBe(502);
});

it('keeps an explicit HTTP status separate from the error code', function (): void {
    $e = GatewayException::fromResponse('jazzcash', 'Slow down.', 'rate_limited', httpStatus: 429);

    expect($e->errorCode())->toBe('rate_limited')
        ->and($e->httpStatus())->toBe(429);
});

it('reports rate_limited with its HTTP status from a real 429 response', function (): void {
    config(['pakpay.http_retries' => 0]);
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['message' => 'Slow down'], 429),
    ]);

    try {
        PakPay::gateway('jazzcash')->status('T123');
        $this->fail('No exception thrown.');
    } catch (GatewayException $e) {
        expect($e->gateway())->toBe('jazzcash')
            ->and($e->errorCode())->toBe('rate_limited')
            ->and($e->httpStatus())->toBe(429);
    }
});
