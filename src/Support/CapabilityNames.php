<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

/**
 * Canonical capability names, with snake_case aliases.
 *
 * capabilities() lists the canonical names (checkout, charge, verifyCallback,
 * smartButton, refund, status, void). supports() also accepts the snake_case
 * spelling of the camelCase names (verify_callback, smart_button) so config
 * files and scripts can use one naming style. The old names keep working —
 * nothing is renamed or removed.
 */
final class CapabilityNames
{
    /** @var array<string, string> alias => canonical */
    private const ALIASES = [
        'verify_callback' => 'verifyCallback',
        'smart_button' => 'smartButton',
    ];

    public static function normalise(string $capability): string
    {
        $capability = trim($capability);

        return self::ALIASES[$capability] ?? $capability;
    }

    /** @return array<string, string> alias => canonical */
    public static function aliases(): array
    {
        return self::ALIASES;
    }
}
