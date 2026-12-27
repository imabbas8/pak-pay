<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Facades\PakPay;

it('doctor --json returns machine-readable checks', function (): void {
    config(['pakpay.default' => 'raast']);

    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $data = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(1)
        ->and($data)->toBeArray()
        ->and($data['ok'])->toBeFalse()
        ->and($data['problems'])->toBeGreaterThan(0)
        ->and($data['default_gateway'])->toBe('raast')
        ->and($data['checks'])->toBeArray()->not->toBeEmpty()
        ->and(collect($data['checks'])->pluck('message')->implode(' '))
        ->toContain('scaffold only');
});

it('doctor --json reports ok when config is clean', function (): void {
    app(\PakPay\PakPay\PakPayManager::class)->extend(
        'doctorbank2',
        static fn (): \PakPay\PakPay\Contracts\GatewayDriver => new class([], 'sandbox') extends \PakPay\PakPay\Drivers\AbstractGatewayDriver
        {
            public function name(): string
            {
                return 'doctorbank2';
            }

            public function capabilities(): array
            {
                return ['charge'];
            }
        }
    );
    config(['pakpay.default' => 'doctorbank2']);

    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $data = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(0)
        ->and($data['ok'])->toBeTrue()
        ->and($data['problems'])->toBe(0)
        ->and($data['mode'])->toBe('sandbox');
});

it('PaymentResult::fromArray round-trips toArray', function (): void {
    $result = new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        transactionId: 'TXN-1',
        orderId: 'ORDER-1',
        amount: 15000,
        gatewayCode: '000',
        message: 'Paid',
        raw: ['pp_ResponseCode' => '000'],
        gateway: 'jazzcash',
        duplicate: true,
        currency: 'PKR',
    );

    $back = PaymentResult::fromArray($result->toArray());

    expect($back->isPaid())->toBeTrue()
        ->and($back->isDuplicate())->toBeTrue()
        ->and($back->toArray())->toBe($result->toArray());
});

it('PaymentStatus::fromArray round-trips toArray', function (): void {
    $status = new PaymentStatus(
        state: PaymentState::PAID,
        transactionId: 'TXN-2',
        amount: 25000,
        gateway: 'payfast',
        currency: 'PKR',
    );

    $back = PaymentStatus::fromArray($status->toArray());

    expect($back->isPaid())->toBeTrue()
        ->and($back->toArray())->toBe($status->toArray());
});

it('RefundResult::fromArray round-trips toArray', function (): void {
    $refund = new RefundResult(
        success: true,
        transactionId: 'TXN-3',
        refundId: 'REF-1',
        amount: 5000,
        gateway: 'jazzcash',
    );

    $back = RefundResult::fromArray($refund->toArray());

    expect($back->toArray())->toBe($refund->toArray());
});

it('DTO fromArray rejects bad data instead of guessing', function (): void {
    expect(fn () => PaymentResult::fromArray(['state' => PaymentState::PAID]))
        ->toThrow(ValidationException::class)
        ->and(fn () => PaymentResult::fromArray(['success' => true, 'state' => 'nope']))
        ->toThrow(ValidationException::class)
        ->and(fn () => PaymentStatus::fromArray(['state' => PaymentState::PAID]))
        ->toThrow(ValidationException::class)
        ->and(fn () => RefundResult::fromArray(['success' => true, 'transaction_id' => 'T', 'amount' => -5]))
        ->toThrow(ValidationException::class)
        ->and(fn () => PaymentResult::fromArray(['success' => true, 'state' => PaymentState::PAID, 'amount' => 10.5]))
        ->toThrow(ValidationException::class);
});

it('supports() accepts snake_case capability aliases, old names still work', function (): void {
    expect(PakPay::gateway('jazzcash')->supports('verifyCallback'))->toBeTrue()
        ->and(PakPay::gateway('jazzcash')->supports('verify_callback'))->toBeTrue()
        ->and(PakPay::gateway('safepay')->supports('smartButton'))->toBeTrue()
        ->and(PakPay::gateway('safepay')->supports('smart_button'))->toBeTrue()
        ->and(PakPay::gateway('easypaisa')->supports('smart_button'))->toBeFalse()
        ->and(PakPay::gateway('raast')->supports('verify_callback'))->toBeFalse();
});

it('fake supports() accepts aliases and reports safepay smartButton', function (): void {
    $safepay = new \PakPay\PakPay\Testing\FakeGatewayDriver('safepay');
    $jazzcash = new \PakPay\PakPay\Testing\FakeGatewayDriver('jazzcash');

    expect($safepay->supports('smart_button'))->toBeTrue()
        ->and($safepay->supports('smartButton'))->toBeTrue()
        ->and($jazzcash->supports('verify_callback'))->toBeTrue();
});
