<?php

declare(strict_types=1);

/**
 * Run one standalone demo in a fresh PHP process, exactly as a user would
 * from the command line, and return its exit code and combined output.
 *
 * @return array{0: int, 1: string}
 */
function runPakPayDemo(string $example): array
{
    $path = dirname(__DIR__, 2) . '/examples/' . $example;
    $output = [];
    $exitCode = 1;

    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>&1', $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

it('runs the standalone JazzCash demo without a Laravel app', function (): void {
    [$exitCode, $output] = runPakPayDemo('demo.php');

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Accepted. paid=yes')
        ->and($output)->toContain('Rejected (as it must be)');
});

it('runs the all-gateways demo without a Laravel app', function (): void {
    [$exitCode, $output] = runPakPayDemo('demo-all-gateways.php');

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('JazzCash tamper: rejected OK')
        ->and($output)->toContain('Safepay webhook: paid=yes')
        ->and($output)->toContain('Demo OK');
});

it('uses the current Safepay sandbox checkout endpoint in the demo', function (): void {
    $demo = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/demo-all-gateways.php');
    $config = (string) file_get_contents(dirname(__DIR__, 2) . '/config/pakpay.php');

    // The demo must not drift from the sandbox checkout URL in config.
    expect($config)->toContain('https://sandbox.api.getsafepay.com/embedded/')
        ->and($demo)->toContain('https://sandbox.api.getsafepay.com/embedded/')
        ->and($demo)->not->toContain('https://sandbox.api.getsafepay.com/checkout/pay');
});
