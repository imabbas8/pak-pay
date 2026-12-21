<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\PakPayException;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\Support\Money;
use PakPay\PakPay\Support\Redactor;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

it('DTOs are immutable and JSON serializable', function (): void {
    $request = new PaymentRequest(amount: 15000, orderId: 'O1');

    expect($request->amount)->toBe(15000)
        ->and(json_decode(json_encode($request), true)['amount'])->toBe(15000);

    $request->amount = 1;
})->throws(LogicException::class, 'immutable');

it('money conversions never use floats', function (): void {
    expect(Money::paisaToDecimal(15005))->toBe('150.05')
        ->and(Money::decimalToPaisa('499.99'))->toBe(49999)
        ->and(Money::decimalToPaisa('150.5'))->toBe(15050)
        ->and(PaymentRequest::fromRupees('499.99', 'O1')->amount)->toBe(49999)
        ->and(fn () => Money::decimalToPaisa('1.234'))->toThrow(ValidationException::class);
});

it('validation errors are part of the PakPayException family', function (): void {
    expect(fn () => new Customer(mobile: '123'))->toThrow(PakPayException::class);
});

it('gateway errors carry gateway, code and HTTP status fields', function (): void {
    Http::fake(['sandbox.jazzcash.test/status' => Http::response(['message' => 'Boom'], 502)]);

    try {
        PakPay::gateway('jazzcash')->status('T1');
        $this->fail('No exception thrown.');
    } catch (GatewayException $e) {
        expect($e->gateway())->toBe('jazzcash')
            ->and($e->errorCode())->toBe('502')
            ->and($e->httpStatus())->toBe(502);
    }
});

it('beginCheckout returns the transaction id with the redirect', function (): void {
    $session = PakPay::gateway('jazzcash')->beginCheckout(
        new PaymentRequest(amount: 10000, orderId: 'O-TRACK')
    );

    expect($session->transactionId)->not->toBeEmpty()
        ->and($session->gateway)->toBe('jazzcash')
        ->and($session->orderId)->toBe('O-TRACK')
        ->and($session->redirect->getTargetUrl())->toContain('/pakpay/redirect/');
});

it('supports() reports real capabilities', function (): void {
    expect(PakPay::gateway('jazzcash')->supports('refund'))->toBeTrue()
        ->and(PakPay::gateway('easypaisa')->supports('refund'))->toBeFalse()
        ->and(PakPay::supports('charge'))->toBeTrue();
});

it('results carry gateway name and creation time', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response([
            'pp_ResponseCode' => '000', 'pp_Amount' => '10000', 'pp_Status' => 'Completed',
        ], 200),
    ]);

    $status = PakPay::gateway('jazzcash')->status('T1');

    expect($status->gateway)->toBe('jazzcash')
        ->and($status->createdAt)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($status->toArray()['gateway'])->toBe('jazzcash');
});

it('fake() swaps gateways for app tests and records calls', function (): void {
    $fake = PakPay::fake();

    $result = PakPay::charge(new PaymentRequest(amount: 10000, orderId: 'O-FAKE'));

    expect($result->isPaid())->toBeTrue()
        ->and($fake->assertCharged('O-FAKE'))->toBeTrue()
        ->and(PakPay::beginCheckout(new PaymentRequest(amount: 10000, orderId: 'O-FAKE-2'))->transactionId)
        ->toBe('fake_txn_O-FAKE-2');
});

it('fires PaymentPaid through the facade', function (): void {
    Event::fake([PaymentPaid::class]);
    PakPay::fake();

    PakPay::charge(new PaymentRequest(amount: 10000, orderId: 'O-EVENT'));

    Event::assertDispatched(PaymentPaid::class);
});

it('redactor masks secrets and personal data before logging', function (): void {
    $clean = Redactor::redact([
        'pp_Password' => 'secret',
        'customer' => ['mobile' => '03019680302', 'name' => 'Abbas'],
        'amount' => 10000,
    ]);

    expect($clean['pp_Password'])->toBe('[redacted]')
        ->and($clean['customer']['mobile'])->toBe('[redacted]')
        ->and($clean['customer']['name'])->toBe('Abbas')
        ->and($clean['amount'])->toBe(10000);
});

it('doctor command runs and reports', function (): void {
    $this->artisan('pakpay:doctor')->assertExitCode(0);
});
