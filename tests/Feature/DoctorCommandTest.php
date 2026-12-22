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

it('doctor accepts a global mode written with different casing and spacing', function (): void {
    config(['pakpay.mode' => ' Production ', 'cache.default' => 'file']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Mode: production (real money)')
        ->and($output)->toContain('PakPay looks ready.');
});

it('doctor fails on missing keys for a used non-default gateway', function (): void {
    // EasyPaisa has credentials configured, so it is in use even though
    // JazzCash is the default: a missing key must fail, not just warn.
    config(['pakpay.gateways.easypaisa.hash_key' => '']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[easypaisa] hash_key is not set.')
        ->and($output)->toContain('Found 1 problem(s) to fix.');
});

it('doctor only warns about an http return url on an unused gateway', function (): void {
    config([
        'pakpay.mode' => 'Production',
        'cache.default' => 'file',
        'pakpay.gateways.easypaisa.store_id' => null,
        'pakpay.gateways.easypaisa.account_num' => null,
        'pakpay.gateways.easypaisa.hash_key' => null,
        'pakpay.gateways.easypaisa.return_url' => 'http://shop.test/easypaisa/return',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('[easypaisa] return_url must be https in production: http://shop.test/easypaisa/return')
        ->and($output)->toContain('PakPay looks ready.');
});

it('doctor checks the return url against the per-gateway mode, not the global mode', function (): void {
    config([
        'pakpay.mode' => 'sandbox',
        'cache.default' => 'file',
        'pakpay.gateways.easypaisa.mode' => 'Production',
        'pakpay.gateways.easypaisa.return_url' => 'http://shop.test/easypaisa/return',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[easypaisa] return_url must be https in production: http://shop.test/easypaisa/return')
        ->and($output)->toContain('Found 1 problem(s) to fix.');
});

it('doctor flags an invalid per-gateway mode once', function (): void {
    config(['pakpay.gateways.easypaisa.mode' => 'prodution']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[easypaisa] mode is [prodution], use sandbox or production.')
        ->and($output)->toContain('Found 1 problem(s) to fix.');
});

it('doctor flags an invalid mode on the default gateway without repeating it', function (): void {
    config(['pakpay.gateways.jazzcash.mode' => 'live']);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[jazzcash] mode is [live], use sandbox or production.')
        ->and($output)->not->toContain('cannot be resolved')
        ->and($output)->toContain('Found 1 problem(s) to fix.');
});

it('doctor checks endpoints for the effective per-gateway mode', function (): void {
    config([
        'cache.default' => 'file',
        'pakpay.gateways.easypaisa.mode' => 'production',
        'pakpay.gateways.easypaisa.endpoints.production.checkout' => 'http://live.easypaisa.test/checkout',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[easypaisa] endpoint checkout is not https: http://live.easypaisa.test/checkout');
});

it('doctor validates a shop profile merged over the base config', function (): void {
    config([
        'cache.default' => 'file',
        'pakpay.gateways.jazzcash.profiles.shop2' => [
            'merchant_id' => 'MC9999',
            'mode' => 'Production',
        ],
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('PakPay looks ready.');
});

it('doctor flags a profile that blanks a required key', function (): void {
    config(['pakpay.gateways.easypaisa.profiles.shop2' => ['hash_key' => '']]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[easypaisa profile shop2] hash_key is not set.')
        ->and($output)->toContain('Found 1 problem(s) to fix.');
});

it('doctor flags an invalid profile mode and an http profile return url in production', function (): void {
    config([
        'cache.default' => 'file',
        'pakpay.gateways.easypaisa.profiles.shop2' => ['mode' => 'live'],
        'pakpay.gateways.easypaisa.profiles.shop3' => [
            'mode' => 'production',
            'return_url' => 'http://shop.test/shop3/return',
        ],
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[easypaisa profile shop2] mode is [live], use sandbox or production.')
        ->and($output)->toContain('[easypaisa profile shop3] return_url must be https in production: http://shop.test/shop3/return');
});

it('doctor accepts a profile that supplies keys the base config leaves empty', function (): void {
    config([
        'pakpay.gateways.easypaisa.store_id' => null,
        'pakpay.gateways.easypaisa.account_num' => null,
        'pakpay.gateways.easypaisa.hash_key' => null,
        'pakpay.gateways.easypaisa.return_url' => null,
        'pakpay.gateways.easypaisa.profiles.shop2' => [
            'store_id' => 'store-2',
            'account_num' => '03019680302',
            'hash_key' => '1234567890123456',
            'return_url' => 'https://shop.test/shop2/return',
        ],
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('PakPay looks ready.');
});

it('doctor flags malformed profile config', function (): void {
    config(['pakpay.gateways.easypaisa.profiles' => ['shop2' => 'MC9999']]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[easypaisa profile shop2] config must be an array of overrides.');
});

it('doctor fails on a forgetting cache when a used gateway runs production under a sandbox global mode', function (): void {
    config([
        'cache.default' => 'array',
        'pakpay.mode' => 'sandbox',
        'pakpay.gateways.easypaisa.mode' => 'production',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('forgets between requests')
        ->and($output)->toContain('Found 1 problem(s) to fix.');
});
