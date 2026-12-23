<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\PaymentMismatchException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function batchOneJazzRequest(string $orderId = 'ORDER-1'): PaymentRequest
{
    return new PaymentRequest(
        amount: 10000,
        orderId: $orderId,
        customer: new Customer(mobile: '03019680302', cnicLast6: '123456'),
    );
}

it('reports an initiated EasyPaisa OTP charge as processing, not paid', function (): void {
    Http::fake([
        'sandbox.easypaisa.test/ma' => Http::response([
            'responseCode' => '0000',
            'responseDesc' => 'OTP sent',
            'transactionId' => 'TXN-9',
        ], 200),
    ]);

    $result = PakPay::gateway('easypaisa')->charge(new PaymentRequest(
        amount: 15000,
        orderId: 'ORDER-OTP',
        customer: new Customer(mobile: '03019680302'),
    ));

    expect($result->state)->toBe(PaymentState::PROCESSING)
        ->and($result->success)->toBeFalse()
        ->and($result->isPaid())->toBeFalse()
        // The gateway reported no amount, so none is invented from the request.
        ->and($result->amount)->toBeNull();
});

it('reports a refused EasyPaisa charge as failed and allows a retry', function (): void {
    Http::fake([
        'sandbox.easypaisa.test/ma' => Http::sequence()
            ->push(['responseCode' => '0014', 'responseDesc' => 'Account not found'], 200)
            ->push(['responseCode' => '0000', 'responseDesc' => 'OTP sent', 'transactionId' => 'TXN-10'], 200),
    ]);

    $request = new PaymentRequest(
        amount: 15000,
        orderId: 'ORDER-RETRY',
        customer: new Customer(mobile: '03019680302'),
    );

    $first = PakPay::gateway('easypaisa')->charge($request);
    expect($first->state)->toBe(PaymentState::FAILED)
        ->and($first->success)->toBeFalse();

    // A definitive failure released the idempotency claim.
    $second = PakPay::gateway('easypaisa')->charge($request);
    expect($second->state)->toBe(PaymentState::PROCESSING);
});

it('refuses a duplicate direct charge instead of debiting twice', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/wallet' => Http::response([
            'pp_ResponseCode' => '000',
            'pp_TxnRefNo' => 'T123',
            'pp_Amount' => '10000',
        ], 200),
    ]);

    $first = PakPay::gateway('jazzcash')->charge(batchOneJazzRequest());
    expect($first->isPaid())->toBeTrue();

    try {
        PakPay::gateway('jazzcash')->charge(batchOneJazzRequest());
        $this->fail('Duplicate charge was not refused.');
    } catch (DuplicatePaymentException $e) {
        expect($e->getMessage())->toContain('Duplicate charge refused');
    }

    Http::assertSentCount(1);
});

it('refuses a duplicate hosted checkout for the same order', function (): void {
    PakPay::gateway('jazzcash')->checkout(batchOneJazzRequest('ORDER-DUP'));

    PakPay::gateway('jazzcash')->checkout(batchOneJazzRequest('ORDER-DUP'));
})->throws(DuplicatePaymentException::class);

it('refuses a duplicate refund, but allows a repeat partial refund with a new key', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000', 'pp_Amount' => '20000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response([
            'pp_ResponseCode' => '000',
            'pp_RetreivalReferenceNo' => 'RRN-1',
        ], 200),
    ]);

    expect(PakPay::gateway('jazzcash')->refund('T123', 5000)->success)->toBeTrue();

    try {
        PakPay::gateway('jazzcash')->refund('T123', 5000);
        $this->fail('Duplicate refund was not refused.');
    } catch (DuplicatePaymentException $e) {
        expect($e->getMessage())->toContain('Duplicate refund refused');
    }

    // Same amount again is legitimate as a second partial refund when the
    // merchant gives it its own idempotency key.
    expect(PakPay::gateway('jazzcash')->refund('T123', 5000, 'refund-2')->success)->toBeTrue();
});

it('acknowledges a duplicate JazzCash callback flagged duplicate, never twice-paid', function (): void {
    $driver = PakPay::gateway('jazzcash');
    $payload = [
        'pp_ResponseCode' => '000',
        'pp_TxnRefNo' => 'T-REPLAY',
        'pp_BillReference' => 'ORDER-1',
        'pp_Amount' => '10000',
    ];
    $payload['pp_SecureHash'] = $driver->secureHash($payload);

    expect($driver->verifyCallback(Request::create('/cb', 'POST', $payload))->isPaid())->toBeTrue();

    $duplicate = $driver->verifyCallback(Request::create('/cb', 'POST', $payload));
    expect($duplicate->isDuplicate())->toBeTrue()
        ->and($duplicate->duplicate)->toBeTrue()
        ->and($duplicate->toArray()['duplicate'])->toBeTrue();
});

it('acknowledges a duplicate EasyPaisa callback flagged duplicate, never twice-paid', function (): void {
    $driver = PakPay::gateway('easypaisa');
    $payload = [
        'amount' => '150.00',
        'orderRefNum' => 'ORDER-1',
        'status' => '0000',
        'transactionId' => 'TXN-REPLAY',
    ];
    $payload['signature'] = $driver->expectedReturnSignature($payload);

    expect($driver->verifyCallback(Request::create('/cb', 'POST', $payload))->isPaid())->toBeTrue();

    $duplicate = $driver->verifyCallback(Request::create('/cb', 'POST', $payload));
    expect($duplicate->isDuplicate())->toBeTrue()
        ->and($duplicate->duplicate)->toBeTrue()
        ->and($duplicate->toArray()['duplicate'])->toBeTrue();
});

it('acknowledges a duplicate NayaPay callback flagged duplicate, never twice-paid', function (): void {
    $driver = PakPay::gateway('nayapay');
    $payload = [
        'amount' => '15000',
        'order_id' => 'ORDER-1',
        'status' => 'paid',
        'transaction_id' => 'NP-REPLAY',
    ];
    $payload['signature'] = $driver->computeSignature($payload);

    expect($driver->verifyCallback(Request::create('/cb', 'POST', $payload))->isPaid())->toBeTrue();

    $duplicate = $driver->verifyCallback(Request::create('/cb', 'POST', $payload));
    expect($duplicate->isDuplicate())->toBeTrue()
        ->and($duplicate->duplicate)->toBeTrue()
        ->and($duplicate->toArray()['duplicate'])->toBeTrue();
});

it('checks a verified result against the expected order and amount', function (): void {
    $result = new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        transactionId: 'T1',
        orderId: 'ORDER-1',
        amount: 15000,
    );

    expect($result->matches('ORDER-1', 15000))->toBeTrue()
        ->and($result->matches('ORDER-2', 15000))->toBeFalse()
        ->and($result->matches('ORDER-1', 10000))->toBeFalse()
        ->and($result->assertMatches('ORDER-1', 15000))->toBe($result);
});

it('throws when a verified result pays a different amount', function (): void {
    $result = new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        orderId: 'ORDER-1',
        amount: 10000,
    );

    $result->assertMatches('ORDER-1', 15000);
})->throws(PaymentMismatchException::class);

it('guards partial refunds against exceeding the captured amount', function (): void {
    expect(PakPay::remainingRefundable(15000, 5000))->toBe(10000)
        ->and(PakPay::remainingRefundable(15000, 20000))->toBe(0);

    PakPay::assertPartialRefundAllowed(15000, 5000, 10000);

    PakPay::assertPartialRefundAllowed(15000, 5000, 10001);
})->throws(GatewayException::class);

it('sends JazzCash transaction times in Asia/Karachi, not server time', function (): void {
    $response = PakPay::gateway('jazzcash')->checkout(batchOneJazzRequest('ORDER-TZ'));
    $token = basename(parse_url($response->getTargetUrl(), PHP_URL_PATH));
    $fields = Cache::get("pakpay:redirect:{$token}")['fields'];

    $sent = DateTimeImmutable::createFromFormat(
        'YmdHis',
        $fields['pp_TxnDateTime'],
        new DateTimeZone('Asia/Karachi')
    );
    $karachiNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi'));

    expect(abs($karachiNow->getTimestamp() - $sent->getTimestamp()))->toBeLessThan(120);
});

it('sets the EasyPaisa expiry from Asia/Karachi time', function (): void {
    $fields = PakPay::gateway('easypaisa')->checkoutFields(new PaymentRequest(
        amount: 15000,
        orderId: 'ORDER-TZ',
    ));

    $expected = (new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi')))
        ->modify('+1 day')
        ->format('Ymd');

    expect(substr($fields['expiryDate'], 0, 8))->toBe($expected);
});

it('round-trips the idempotency key through PaymentRequest arrays', function (): void {
    $request = new PaymentRequest(amount: 15000, orderId: 'ORDER-1', idempotencyKey: 'attempt-1');

    expect($request->toArray()['idempotency_key'])->toBe('attempt-1')
        ->and(PaymentRequest::fromArray($request->toArray())->idempotencyKey)->toBe('attempt-1');
});
