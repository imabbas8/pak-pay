<?php

declare(strict_types=1);
use PakPay\PakPay\Drivers\PayFastDriver;
use PakPay\PakPay\Drivers\RaastDriver;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Exceptions\UnsupportedFlowException;
use PakPay\PakPay\Facades\PakPay;

it('resolves PayFast and the Raast scaffold', function (): void {
    expect(PakPay::gateway('payfast')->inner())->toBeInstanceOf(PayFastDriver::class);
    expect(PakPay::gateway('raast')->inner())->toBeInstanceOf(RaastDriver::class);
});

it('PayFast is implemented and Raast remains a scaffold', function (): void {
    expect(PakPay::gateway('payfast')->supports('checkout'))->toBeTrue();
});

it('Raast scaffold does not claim any capability', function (): void {
    $raast = PakPay::gateway('raast');

    expect($raast->capabilities())->toBe([])
        ->and($raast->supports('checkout'))->toBeFalse()
        ->and($raast->supports('charge'))->toBeFalse()
        ->and($raast->supports('verifyCallback'))->toBeFalse()
        ->and($raast->supports('refund'))->toBeFalse()
        ->and($raast->supports('status'))->toBeFalse();
});

it('Raast scaffold throws UnsupportedFlow for checkout', function (): void {
    PakPay::gateway('raast')->checkout(new PaymentRequest(amount: 15000, orderId: 'ORDER-1'));
})->throws(UnsupportedFlowException::class);
