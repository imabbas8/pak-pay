<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

/**
 * Strip secrets and personal data from a payload before logging it.
 * Keys matching password/secret/token/signature/cnic/mobile/phone/email/card,
 * secured_key/api_key/client_key/otp/pin/iban/account_num are
 * masked recursively; everything else is kept for debugging.
 */
final class Redactor
{
    private const SENSITIVE = '/pass|secret|token|signature|hash|salt|cnic|mobile|msisdn|phone|email|card|credentials|authorization|secured[_-]?key|api[_-]?key|client[_-]?key|otp|pin|iban|account[_-]?num/i';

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
