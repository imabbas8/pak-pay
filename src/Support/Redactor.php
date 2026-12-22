<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

/**
 * Strip secrets and personal data from a payload before logging it.
 * Keys matching password/secret/token/signature/cnic/mobile/email/card are
 * masked recursively; everything else is kept for debugging.
 */
final class Redactor
{
    private const SENSITIVE = '/pass|secret|token|signature|hash|salt|cnic|mobile|msisdn|email|card|credentials|authorization/i';
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public static function redact(array $payload): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            if (preg_match(self::SENSITIVE, (string) $key) === 1) {
                $out[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $out[$key] = self::redact($value);
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
