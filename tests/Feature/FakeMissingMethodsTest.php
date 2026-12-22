<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Facades\PakPay;

it('voids through the fake and through the facade', function (): void {
    $fake = PakPay::fake();

    $direct = PakPay::gateway('payfast')->void('TXN-1', 'void-key-1');
    $viaFacade = PakPay::void('TXN-2');

    expect($direct->state)->toBe(PaymentState::CANCELLED)
        ->and($direct->transactionId)->toBe('TXN-1')
        ->and($direct->isFinal())->toBeTrue()
        ->and($viaFacade->state)->toBe(PaymentState::CANCELLED)
        ->and($viaFacade->transactionId)->toBe('TXN-2')
        ->and($fake->calls[0]['method'])->toBe('void')
        ->and($fake->calls[0]['args'])->toBe(['TXN-1', 'void-key-1'])
        ->and($fake->calls[0]['idempotency_key'])->toBe('void-key-1')
        ->and($fake->calls[1]['idempotency_key'])->toBeNull();
});

it('returns Safepay-shaped smart button data through the fake', function (): void {
    $fake = PakPay::fake();

    $data = PakPay::smartButtonData(new PaymentRequest(
        amount: 25000,
        orderId: 'O-BUTTON',
        idempotencyKey: 'button-key-1',
    ));

    expect($data)->toBe([
        'environment' => 'sandbox',
        'clientKey' => 'fake_client_key',
        'tracker' => 'fake_txn_O-BUTTON',
        'orderId' => 'O-BUTTON',
        'amount' => '25000',
        'currency' => 'PKR',
    ])
        ->and($fake->calls[0]['method'])->toBe('smartButtonData')
        ->and($fake->calls[0]['idempotency_key'])->toBe('button-key-1');
});

it('renders a checkout form through the fake with escaped fields', function (): void {
    $fake = PakPay::fake();

    $html = PakPay::checkoutForm(new PaymentRequest(
        amount: 10000,
        orderId: 'O-"FORM"',
        idempotencyKey: 'form-key-1',
    ));

    expect($html)->toContain('method="POST"')
        ->toContain('fake.pakpay.test/checkout/')
        ->toContain('name="order_id" value="O-&quot;FORM&quot;"')
        ->toContain('name="amount" value="10000"')
        ->toContain('name="currency" value="PKR"')
        ->not->toContain('value="O-"FORM""')
        ->and($fake->calls[0]['method'])->toBe('checkoutForm')
        ->and($fake->calls[0]['idempotency_key'])->toBe('form-key-1');
});

it('records idempotency keys for refund, charge and checkout', function (): void {
    $fake = PakPay::fake();

    PakPay::refund('TXN-9', 5000, 'refund-key-1');
    PakPay::charge(new PaymentRequest(amount: 10000, orderId: 'O-KEY', idempotencyKey: 'charge-key-1'));
    PakPay::beginCheckout(new PaymentRequest(amount: 10000, orderId: 'O-KEY-2'));
    PakPay::status('TXN-9');

    expect($fake->calls[0]['args'])->toBe(['TXN-9', 5000, 'refund-key-1'])
        ->and($fake->calls[0]['idempotency_key'])->toBe('refund-key-1')
        ->and($fake->calls[1]['idempotency_key'])->toBe('charge-key-1')
        ->and($fake->calls[2]['method'])->toBe('checkout')
        ->and($fake->calls[2]['idempotency_key'])->toBeNull()
        ->and($fake->calls[3]['idempotency_key'])->toBeNull();
});

it('only claims capabilities the fake implements', function (): void {
    $fake = PakPay::fake();

    expect($fake->supports('void'))->toBeTrue()
        ->and($fake->supports('smartButton'))->toBeTrue()
        ->and($fake->supports('smartButtonData'))->toBeTrue()
        ->and($fake->supports('checkoutForm'))->toBeTrue()
        ->and($fake->supports('refund'))->toBeTrue()
        ->and($fake->supports('teleport'))->toBeFalse()
        ->and($fake->capabilities())->toContain('void', 'smartButtonData', 'checkoutForm');
});
