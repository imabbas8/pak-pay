<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\Drivers\AbstractGatewayDriver;
use PakPay\PakPay\PakPayManager;

/**
 * A merchant-supplied driver used as the default gateway.
 */
final class DoctorCustomDriver extends AbstractGatewayDriver
{
    public function name(): string
    {
        return 'doctorbank';
    }

    public function capabilities(): array
    {
        return ['charge'];
    }
}

// Artisan::call() plus Artisan::output() is used instead of
// expectsOutputToContain(), which only exists on Laravel 9+, so these tests
// also run on the Laravel 8 matrix line.

it('doctor flags the Raast scaffold as the default gateway', function (): void {
    config(['pakpay.default' => 'raast']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Default gateway: raast')
        ->and($output)->toContain('scaffold only')
        ->and($output)->not->toContain('PakPay looks ready.');
});

it('doctor flags an unknown default gateway instead of reporting ready', function (): void {
    config(['pakpay.default' => 'jazzcahs']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Default gateway [jazzcahs] cannot be resolved')
        ->and($output)->not->toContain('PakPay looks ready.');
});

it('doctor flags an empty default gateway', function (): void {
    config(['pakpay.default' => '']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('PAKPAY_GATEWAY is not set')
        ->and($output)->not->toContain('PakPay looks ready.');
});

it('doctor counts missing keys for a default gateway written with a variant spelling', function (): void {
    config([
        'pakpay.default' => 'Jazz-Cash',
        'pakpay.gateways.jazzcash.merchant_id' => '',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Default gateway: jazzcash')
        ->and($output)->toContain('[jazzcash] merchant_id is not set.');
});

it('doctor accepts a custom gateway registered with extend() as the default', function (): void {
    app(PakPayManager::class)->extend('doctorbank', static fn (): GatewayDriver => new DoctorCustomDriver([], 'sandbox'));
    config(['pakpay.default' => 'doctorbank']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Default gateway: doctorbank')
        ->and($output)->not->toContain('cannot be resolved');
});
