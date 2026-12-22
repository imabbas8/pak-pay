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

it('doctor --json prints one parseable object and exits successfully when ready', function (): void {
    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $output = Artisan::output();
    $data = json_decode(trim($output), true);

    expect($exitCode)->toBe(0)
        ->and($data)->toBeArray()
        ->and($data['ok'])->toBeTrue()
        ->and($data['mode'])->toBe('sandbox')
        ->and($data['default'])->toBe('jazzcash')
        ->and($data['problems'])->toBe([])
        ->and($data['gateways'])->toHaveKeys(['jazzcash', 'easypaisa', 'safepay', 'nayapay', 'payfast'])
        ->and($data['gateways']['jazzcash']['default'])->toBeTrue()
        ->and($data['gateways']['jazzcash']['missing_keys'])->toBe([])
        ->and($data['gateways']['easypaisa']['default'])->toBeFalse()
        ->and($data['cache']['working'])->toBeTrue()
        ->and($output)->not->toContain('PakPay looks ready.')
        ->and($output)->not->toContain('Mode:');
});

it('doctor --json reports the Raast scaffold default as a problem and fails', function (): void {
    config(['pakpay.default' => 'raast']);

    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $data = json_decode(trim(Artisan::output()), true);

    expect($exitCode)->toBe(1)
        ->and($data['ok'])->toBeFalse()
        ->and($data['default'])->toBe('raast')
        ->and(implode(' ', $data['problems']))->toContain('scaffold only');
});

it('doctor --json separates missing keys into problems for the default and warnings otherwise', function (): void {
    config([
        'pakpay.gateways.jazzcash.merchant_id' => '',
        'pakpay.gateways.easypaisa.hash_key' => '',
    ]);

    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $data = json_decode(trim(Artisan::output()), true);

    expect($exitCode)->toBe(1)
        ->and($data['ok'])->toBeFalse()
        ->and($data['problems'])->toContain('[jazzcash] merchant_id is not set.')
        ->and($data['warnings'])->toContain('[easypaisa] hash_key is not set.')
        ->and($data['gateways']['jazzcash']['missing_keys'])->toBe(['merchant_id'])
        ->and($data['gateways']['jazzcash']['problems'])->toContain('[jazzcash] merchant_id is not set.')
        ->and($data['gateways']['easypaisa']['missing_keys'])->toBe(['hash_key'])
        ->and($data['gateways']['easypaisa']['warnings'])->toContain('[easypaisa] hash_key is not set.');
});

it('doctor --json reports an invalid mode as configured', function (): void {
    config(['pakpay.mode' => 'prodution']);

    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $data = json_decode(trim(Artisan::output()), true);

    expect($exitCode)->toBe(1)
        ->and($data['ok'])->toBeFalse()
        ->and($data['mode'])->toBe('prodution')
        ->and(implode(' ', $data['problems']))->toContain('PAKPAY_MODE is [prodution]');
});

it('doctor --json reports an empty default as null', function (): void {
    config(['pakpay.default' => '']);

    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $data = json_decode(trim(Artisan::output()), true);

    expect($exitCode)->toBe(1)
        ->and($data['default'])->toBeNull()
        ->and(implode(' ', $data['problems']))->toContain('PAKPAY_GATEWAY is not set');
});

it('doctor --json puts an http return url in production under that gateway', function (): void {
    config([
        'pakpay.mode' => 'production',
        'cache.default' => 'file',
        'pakpay.gateways.easypaisa.return_url' => 'http://shop.test/easypaisa/return',
    ]);

    $exitCode = Artisan::call('pakpay:doctor', ['--json' => true]);
    $data = json_decode(trim(Artisan::output()), true);

    expect($exitCode)->toBe(1)
        ->and($data['mode'])->toBe('production')
        ->and($data['gateways']['easypaisa']['problems'])
        ->toContain('[easypaisa] return_url must be https in production: http://shop.test/easypaisa/return');
});

it('doctor without --json keeps the human output', function (): void {
    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Mode: sandbox')
        ->and($output)->toContain('Default gateway: jazzcash')
        ->and($output)->toContain('PakPay looks ready.')
        ->and(trim($output))->not->toStartWith('{');
});
