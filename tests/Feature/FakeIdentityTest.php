<?php

declare(strict_types=1);

use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\Drivers\AbstractGatewayDriver;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\PakPayManager;
use PakPay\PakPay\Testing\FakeGatewayDriver;
use Illuminate\Http\Request;

/**
 * A custom gateway whose real driver must never run under fake().
 */
final class FakeIdentityCustomDriver extends AbstractGatewayDriver
{
    public static int $charges = 0;

    public function name(): string
    {
        return 'acmebank';
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        self::$charges++;

        return new PaymentResult(
            success: true,
            state: PaymentState::PAID,
            transactionId: 'ACME-REAL',
            orderId: $request->orderId,
            amount: $request->amount,
            gateway: 'acmebank',
        );
    }
}

it('labels fake results with the gateway that was actually called', function (): void {
    $fake = PakPay::fake();

    expect($fake->name())->toBe('jazzcash')
        ->and(PakPay::gateway('easypaisa'))->toBeInstanceOf(FakeGatewayDriver::class)
        ->and(PakPay::gateway('easypaisa')->name())->toBe('easypaisa')
        ->and(PakPay::gateway('JazzCash')->name())->toBe('jazzcash');

    $charge = PakPay::gateway('easypaisa')->charge(new PaymentRequest(amount: 10000, orderId: 'O-EP'));
    $session = PakPay::gateway('safepay')->beginCheckout(new PaymentRequest(amount: 10000, orderId: 'O-SP'));
    $status = PakPay::gateway('nayapay')->status('TXN-1');
    $refund = PakPay::gateway('payfast')->refund('TXN-2', 5000);
    $callback = PakPay::gateway('raast')->verifyCallback(Request::create('/cb', 'POST', [
        'transaction_id' => 'TXN-3',
        'order_id' => 'O-RA',
        'amount' => 7000,
    ]));

    expect($charge->gateway)->toBe('easypaisa')
        ->and($session->gateway)->toBe('safepay')
        ->and($status->gateway)->toBe('nayapay')
        ->and($refund->gateway)->toBe('payfast')
        ->and($callback->gateway)->toBe('raast')
        ->and($fake->assertCharged('O-EP'))->toBeTrue()
        ->and(array_column($fake->calls, 'gateway'))
        ->toBe(['easypaisa', 'safepay', 'nayapay', 'payfast', 'raast']);
});

it('shares the queued charge results across gateway fakes', function (): void {
    $fake = PakPay::fake();
    $fake->queueChargeResult(new PaymentResult(
        success: false,
        state: PaymentState::FAILED,
        orderId: 'O-QUEUED',
        amount: 10000,
        gateway: 'easypaisa',
    ));

    $result = PakPay::gateway('easypaisa')->charge(new PaymentRequest(amount: 10000, orderId: 'O-QUEUED'));

    expect($result->state)->toBe(PaymentState::FAILED)
        ->and($fake->calls)->toHaveCount(1);
});

it('resolves a merchant profile to the fake, not a real driver', function (): void {
    config()->set('pakpay.gateways.jazzcash.profiles.shop2', [
        'merchant_id' => 'MC9999',
        'mode' => 'production',
    ]);

    $fake = PakPay::fake();
    $driver = PakPay::gateway('jazzcash', profile: 'shop2');

    expect($driver)->toBeInstanceOf(FakeGatewayDriver::class)
        ->and($driver->name())->toBe('jazzcash')
        ->and($driver->profile())->toBe('shop2');

    $result = $driver->charge(new PaymentRequest(amount: 10000, orderId: 'O-SHOP2'));

    expect($result->gateway)->toBe('jazzcash')
        ->and($fake->assertCharged('O-SHOP2'))->toBeTrue()
        ->and($fake->calls[0]['gateway'])->toBe('jazzcash')
        ->and($fake->calls[0]['profile'])->toBe('shop2');
});

it('still rejects an unknown profile under fake()', function (): void {
    PakPay::fake();

    PakPay::gateway('jazzcash', profile: 'nosuchshop');
})->throws(GatewayException::class, 'No profile [nosuchshop]');

it('swaps a custom gateway registered before fake()', function (): void {
    FakeIdentityCustomDriver::$charges = 0;
    app(PakPayManager::class)->extend(
        'acmebank',
        static fn (): GatewayDriver => new FakeIdentityCustomDriver([], 'sandbox')
    );

    $fake = PakPay::fake();
    $driver = PakPay::gateway('acmebank');
    $result = $driver->charge(new PaymentRequest(amount: 15000, orderId: 'O-ACME'));

    expect($driver)->toBeInstanceOf(FakeGatewayDriver::class)
        ->and($driver->name())->toBe('acmebank')
        ->and($result->gateway)->toBe('acmebank')
        ->and($result->transactionId)->toBe('fake_txn_O-ACME')
        ->and(FakeIdentityCustomDriver::$charges)->toBe(0)
        ->and($fake->assertCharged('O-ACME'))->toBeTrue();
});

it('swaps a custom gateway registered after fake()', function (): void {
    FakeIdentityCustomDriver::$charges = 0;
    $fake = PakPay::fake();

    app(PakPayManager::class)->extend(
        'acmebank',
        static fn (): GatewayDriver => new FakeIdentityCustomDriver([], 'sandbox')
    );

    $result = PakPay::gateway('acmebank')->charge(new PaymentRequest(amount: 15000, orderId: 'O-ACME-2'));

    expect($result->gateway)->toBe('acmebank')
        ->and(FakeIdentityCustomDriver::$charges)->toBe(0)
        ->and($fake->assertCharged('O-ACME-2'))->toBeTrue();
});

it('keeps custom gateways faked when fake() is called again', function (): void {
    app(PakPayManager::class)->extend(
        'acmebank',
        static fn (): GatewayDriver => new FakeIdentityCustomDriver([], 'sandbox')
    );

    PakPay::fake();
    $fake = PakPay::fake();

    $result = PakPay::gateway('acmebank')->charge(new PaymentRequest(amount: 15000, orderId: 'O-ACME-3'));

    expect($result->gateway)->toBe('acmebank')
        ->and($fake->assertCharged('O-ACME-3'))->toBeTrue()
        ->and($fake->calls)->toHaveCount(1);
});
