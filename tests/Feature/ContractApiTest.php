<?php

declare(strict_types=1);

use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\PakPayManager;
use PakPay\PakPay\Testing\FakeGatewayDriver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A driver implementing the contract directly, without extending
 * AbstractGatewayDriver. It must provide every contract method itself.
 */
final class DirectContractDriver implements GatewayDriver
{
    public function name(): string
    {
        return 'directbank';
    }

    public function capabilities(): array
    {
        return ['checkout', 'beginCheckout', 'charge'];
    }

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        return new CheckoutSession(
            redirect: new RedirectResponse('https://directbank.test/checkout/' . $request->orderId),
            transactionId: 'DIRECT-' . $request->orderId,
            gateway: $this->name(),
            orderId: $request->orderId,
        );
    }

    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->beginCheckout($request)->redirect;
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(
            success: true,
            state: PaymentState::PAID,
            transactionId: 'DIRECT-' . $request->orderId,
            orderId: $request->orderId,
            amount: $request->amount,
            gateway: $this->name(),
        );
    }

    public function verifyCallback(Request $request): PaymentResult
    {
        return new PaymentResult(
            success: true,
            state: PaymentState::PAID,
            gateway: $this->name(),
        );
    }

    public function refund(string $txnId, int $amount): RefundResult
    {
        return new RefundResult(
            success: true,
            transactionId: $txnId,
            refundId: 'DIRECT-REFUND-' . $txnId,
            amount: $amount,
            gateway: $this->name(),
        );
    }

    public function status(string $txnId): PaymentStatus
    {
        return new PaymentStatus(
            state: PaymentState::PAID,
            transactionId: $txnId,
            gateway: $this->name(),
        );
    }
}

it('declares identity, capability and checkout session methods on the contract', function (): void {
    $contract = new ReflectionClass(GatewayDriver::class);

    foreach (['name', 'capabilities', 'supports', 'beginCheckout'] as $method) {
        expect($contract->hasMethod($method))->toBeTrue($method);
    }

    expect((string) $contract->getMethod('name')->getReturnType())->toBe('string')
        ->and((string) $contract->getMethod('capabilities')->getReturnType())->toBe('array')
        ->and((string) $contract->getMethod('supports')->getReturnType())->toBe('bool')
        ->and((string) $contract->getMethod('beginCheckout')->getReturnType())
        ->toBe(CheckoutSession::class);
});

it('lets a direct contract implementer work through the manager', function (): void {
    app(PakPayManager::class)->extend(
        'directbank',
        static fn (): GatewayDriver => new DirectContractDriver()
    );
    config(['pakpay.default' => 'directbank']);

    $session = PakPay::beginCheckout(new PaymentRequest(amount: 10000, orderId: 'O-DIRECT'));

    expect(PakPay::name())->toBe('directbank')
        ->and(PakPay::capabilities())->toBe(['checkout', 'beginCheckout', 'charge'])
        ->and(PakPay::supports('charge'))->toBeTrue()
        ->and(PakPay::supports('refund'))->toBeFalse()
        ->and($session)->toBeInstanceOf(CheckoutSession::class)
        ->and($session->transactionId)->toBe('DIRECT-O-DIRECT')
        ->and($session->gateway)->toBe('directbank');
});

it('exposes name and capabilities for a shipped gateway through the facade', function (): void {
    // The default gateway in tests is jazzcash.
    expect(PakPay::name())->toBe('jazzcash')
        ->and(PakPay::capabilities())->toContain('checkout')
        ->and(PakPay::capabilities())->toContain('refund')
        ->and(PakPay::gateway('safepay')->name())->toBe('safepay')
        ->and(PakPay::gateway('raast')->capabilities())->toBe([]);
});

it('gives the fake the full contract surface', function (): void {
    $fake = PakPay::fake();

    expect($fake)->toBeInstanceOf(FakeGatewayDriver::class)
        ->and($fake)->toBeInstanceOf(GatewayDriver::class)
        ->and($fake->name())->toBe('jazzcash')
        ->and($fake->capabilities())->toBe(
            ['checkout', 'beginCheckout', 'charge', 'verifyCallback', 'refund', 'status']
        )
        ->and($fake->supports('refund'))->toBeTrue()
        ->and(PakPay::name())->toBe('jazzcash')
        ->and(PakPay::capabilities())->toContain('beginCheckout');
});
