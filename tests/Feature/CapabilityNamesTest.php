<?php

declare(strict_types=1);

use PakPay\PakPay\Drivers\AbstractGatewayDriver;
use PakPay\PakPay\Facades\PakPay;

/**
 * A custom driver that still declares the legacy Safepay spelling.
 */
final class LegacyCapabilityDriver extends AbstractGatewayDriver
{
    public function name(): string
    {
        return 'legacybank';
    }

    public function capabilities(): array
    {
        return ['checkout', 'smartButton'];
    }
}

it('aligns Safepay capability name with the smartButtonData flow', function (): void {
    $safepay = PakPay::gateway('safepay');

    expect($safepay->supports('smartButtonData'))->toBeTrue()
        ->and($safepay->capabilities())->toContain('smartButtonData')
        ->and($safepay->capabilities())->not->toContain('smartButton');
});

it('still answers the legacy smartButton spelling', function (): void {
    expect(PakPay::gateway('safepay')->supports('smartButton'))->toBeTrue()
        ->and(PakPay::gateway('jazzcash')->supports('smartButton'))->toBeFalse()
        ->and(PakPay::gateway('jazzcash')->supports('smartButtonData'))->toBeFalse();
});

it('answers the canonical name for a driver declaring the legacy name', function (): void {
    $driver = new LegacyCapabilityDriver([], 'sandbox');

    expect($driver->supports('smartButton'))->toBeTrue()
        ->and($driver->supports('smartButtonData'))->toBeTrue()
        ->and($driver->supports('checkoutForm'))->toBeFalse();
});

it('reports the JazzCash checkoutForm flow as supported', function (): void {
    expect(PakPay::gateway('jazzcash')->supports('checkoutForm'))->toBeTrue()
        ->and(PakPay::gateway('jazzcash')->capabilities())->toContain('checkoutForm')
        ->and(PakPay::gateway('easypaisa')->supports('checkoutForm'))->toBeFalse()
        // The facade checks the default gateway, which is jazzcash in tests.
        ->and(PakPay::supports('checkoutForm'))->toBeTrue()
        ->and(PakPay::supports('smartButtonData'))->toBeFalse();
});

it('matches every shipped driver flow to its supports answer', function (): void {
    // Capability names are the flow method names. Signing helpers such as
    // secureHash() are not flows and are deliberately not capabilities.
    $flows = [
        'checkout', 'beginCheckout', 'checkoutFields', 'checkoutForm',
        'smartButtonData', 'charge', 'verifyCallback', 'refund', 'status',
        'void',
    ];

    $expected = [
        'jazzcash' => ['checkout', 'beginCheckout', 'checkoutForm', 'charge', 'verifyCallback', 'refund', 'status'],
        'easypaisa' => ['checkout', 'beginCheckout', 'checkoutFields', 'charge', 'verifyCallback', 'status'],
        'safepay' => ['checkout', 'beginCheckout', 'smartButtonData', 'verifyCallback', 'refund', 'status'],
        'nayapay' => ['checkout', 'beginCheckout', 'checkoutFields', 'verifyCallback', 'status'],
        'payfast' => ['checkout', 'beginCheckout', 'checkoutFields', 'verifyCallback', 'refund', 'status', 'void'],
        'raast' => [],
    ];

    foreach ($expected as $gateway => $capabilities) {
        $driver = PakPay::gateway($gateway);

        expect($driver->capabilities())->toBe($capabilities, $gateway);

        foreach ($flows as $flow) {
            expect($driver->supports($flow))
                ->toBe(in_array($flow, $capabilities, true), "{$gateway} supports({$flow})");
        }

        // Every claimed capability is a real method on the driver, so
        // supports() can never claim a flow that does not exist.
        foreach ($capabilities as $capability) {
            expect(method_exists($driver, $capability))
                ->toBeTrue("{$gateway} has {$capability}()");
        }

        // The legacy alias only ever answers for Safepay.
        expect($driver->supports('smartButton'))->toBe($gateway === 'safepay', "{$gateway} smartButton alias");
    }
});
