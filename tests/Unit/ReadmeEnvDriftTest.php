<?php

declare(strict_types=1);

it('documents every env key from config/pakpay.php in the README', function (): void {
    $root = dirname(__DIR__, 2);
    $config = (string) file_get_contents($root . '/config/pakpay.php');
    $readme = (string) file_get_contents($root . '/README.md');

    preg_match_all("/env\\('([A-Z0-9_]+)'/", $config, $matches);
    $keys = array_values(array_unique($matches[1]));

    // Guard against the regex silently matching nothing, which would make
    // this test pass while checking nothing at all.
    expect($keys)->not->toBeEmpty();

    $missing = array_values(array_filter(
        $keys,
        static fn (string $key): bool => ! str_contains($readme, $key)
    ));

    if ($missing !== []) {
        $this->fail(
            'README.md does not document these env keys from config/pakpay.php: '
            . implode(', ', $missing)
            . '. Add them to the environment settings table.'
        );
    }

    expect($missing)->toBe([]);
});
