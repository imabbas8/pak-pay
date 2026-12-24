<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

use PakPay\PakPay\Exceptions\ValidationException;

/** Integer-only money conversions. Floats never touch an amount. */
final class Money
{
    /** 15000 paisa -> "150.00" */
    public static function paisaToDecimal(int $paisa): string
    {
        $sign = $paisa < 0 ? '-' : '';
        $abs = abs($paisa);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "150.00" / "150" / "150.5" -> 15000 / 15000 / 15050 paisa. Rejects >2 decimals. */
    public static function decimalToPaisa(string $decimal): int
    {
        $decimal = trim($decimal);
        if (preg_match('/^-?\d+(\.\d{1,2})?$/', $decimal) !== 1) {
            throw new ValidationException("Amount [{$decimal}] is not a valid decimal amount with at most 2 decimal places.");
        }
        $negative = str_starts_with($decimal, '-');
        $decimal = ltrim($decimal, '-');
        [$whole, $frac] = array_pad(explode('.', $decimal, 2), 2, '');
        // Bound the digit count before casting: a huge digit string would
        // silently saturate to PHP_INT_MAX instead of failing loudly.
        if (strlen(ltrim($whole, '0')) > 15) {
            throw new ValidationException("Amount [{$decimal}] is too large.");
        }
        $paisa = ((int) $whole * 100) + (int) str_pad($frac, 2, '0');

        return $negative ? -$paisa : $paisa;
    }

    /** Rupees given as a decimal string -> paisa, e.g. Money::rupees('499.99') === 49999. */
    public static function rupees(string $rupees): int
    {
        return self::decimalToPaisa($rupees);
    }
}
