<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\Testing\FakeGatewayDriver;
use Illuminate\Http\Request;

it('returns queued callback results in order, then the paid default', function (): void {
    $fake = PakPay::fake();
    $fake->queueCallbackResult(new PaymentResult(
        success: false,
        state: PaymentState::FAILED,
        transactionId: 'TXN-CB-1',
        orderId: 'O-CB',
        amount: 10000,
        gateway: 'jazzcash',
    ));

    $failed = PakPay::verifyCallback(Request::create('/cb', 'POST', ['order_id' => 'O-CB']));
    $default = PakPay::verifyCallback(Request::create('/cb', 'POST', [
        'transaction_id' => 'TXN-CB-2',
        'order_id' => 'O-CB-2',
        'amount' => 10000,
    ]));

    expect($failed->state)->toBe(PaymentState::FAILED)
        ->and($failed->isPaid())->toBeFalse()
        ->and($default->isPaid())->toBeTrue()
        ->and($default->transactionId)->toBe('TXN-CB-2');
});

it('returns queued status results in order, then the paid default', function (): void {
    $fake = PakPay::fake();
    $fake->queueStatusResult(new PaymentStatus(
        state: PaymentState::PENDING,
        transactionId: 'TXN-ST-1',
        gateway: 'jazzcash',
    ))->queueStatusResult(new PaymentStatus(
        state: PaymentState::FAILED,
        transactionId: 'TXN-ST-1',
        gateway: 'jazzcash',
    ));

    expect(PakPay::status('TXN-ST-1')->state)->toBe(PaymentState::PENDING)
        ->and(PakPay::status('TXN-ST-1')->state)->toBe(PaymentState::FAILED)
        ->and(PakPay::status('TXN-ST-1')->state)->toBe(PaymentState::PAID);
});

it('returns queued refund results in order, then the success default', function (): void {
    $fake = PakPay::fake();
    $fake->queueRefundResult(new RefundResult(
        success: false,
        transactionId: 'TXN-RF-1',
        amount: 5000,
        message: 'Refund refused.',
        gateway: 'jazzcash',
    ));

    $refused = PakPay::refund('TXN-RF-1', 5000);
    $default = PakPay::refund('TXN-RF-1', 5000);

    expect($refused->success)->toBeFalse()
        ->and($refused->message)->toBe('Refund refused.')
        ->and($default->success)->toBeTrue()
        ->and($default->refundId)->toBe('fake_refund_TXN-RF-1');
});

it('mirrors the real gateway capabilities', function (): void {
    expect((new FakeGatewayDriver('easypaisa'))->supports('refund'))->toBeFalse()
        ->and((new FakeGatewayDriver('easypaisa'))->supports('charge'))->toBeTrue()
        ->and((new FakeGatewayDriver('jazzcash'))->supports('refund'))->toBeTrue()
        ->and((new FakeGatewayDriver('safepay'))->supports('charge'))->toBeFalse()
        ->and((new FakeGatewayDriver('safepay'))->supports('smartButton'))->toBeTrue()
        ->and((new FakeGatewayDriver('payfast'))->supports('void'))->toBeTrue()
        ->and((new FakeGatewayDriver('raast'))->capabilities())->toBe([])
        ->and((new FakeGatewayDriver('raast'))->supports('checkout'))->toBeFalse()
        ->and((new FakeGatewayDriver('easypaisa'))->capabilities())
        ->toBe(PakPay::gateway('easypaisa')->capabilities());
});

it('mirrors the default gateway capabilities through fake()', function (): void {
    config()->set('pakpay.default', 'easypaisa');

    $fake = PakPay::fake();

    expect($fake->name())->toBe('easypaisa')
        ->and($fake->supports('refund'))->toBeFalse()
        ->and(PakPay::supports('refund'))->toBeFalse()
        ->and(PakPay::supports('charge'))->toBeTrue();
});

it('reports the implemented flows for an unknown gateway name', function (): void {
    $fake = new FakeGatewayDriver();

    expect($fake->capabilities())->toBe(['checkout', 'charge', 'verifyCallback', 'refund', 'status'])
        ->and($fake->supports('refund'))->toBeTrue()
        ->and($fake->supports('teleport'))->toBeFalse();
});

it('asserts checkout, refund and nothing charged', function (): void {
    $fake = PakPay::fake();

    expect($fake->assertNothingCharged())->toBeTrue()
        ->and($fake->assertCheckout())->toBeFalse()
        ->and($fake->assertRefunded())->toBeFalse();

    PakPay::beginCheckout(new PaymentRequest(amount: 10000, orderId: 'O-OUT'));
    PakPay::refund('TXN-OUT', 4000);

    expect($fake->assertCheckout())->toBeTrue()
        ->and($fake->assertCheckout('O-OUT'))->toBeTrue()
        ->and($fake->assertCheckout('O-OTHER'))->toBeFalse()
        ->and($fake->assertRefunded())->toBeTrue()
        ->and($fake->assertRefunded('TXN-OUT'))->toBeTrue()
        ->and($fake->assertRefunded('TXN-OUT', 4000))->toBeTrue()
        ->and($fake->assertRefunded('TXN-OUT', 9999))->toBeFalse()
        ->and($fake->assertRefunded('TXN-OTHER'))->toBeFalse()
        ->and($fake->assertNothingCharged())->toBeTrue()
        ->and($fake->assertCharged())->toBeFalse();

    PakPay::charge(new PaymentRequest(amount: 10000, orderId: 'O-OUT'));

    expect($fake->assertNothingCharged())->toBeFalse()
        ->and($fake->assertCharged('O-OUT'))->toBeTrue();
});
