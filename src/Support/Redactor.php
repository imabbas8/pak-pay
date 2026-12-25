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
    private const SENSITIVE = '/pass|secret|token|signature|hash|salt|cnic|mobile|msisdn|phone|email|card|credentials|authorization|secured[_-]?key|api[_-]?key|client[_-]?key|private[_-]?key|otp|pin|iban|account[_-]?num|tbt|bearer|cookie|session|wa[_-]?id|recipient|^to$|^auth$/i';

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public static function redact(array $payload): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            if (preg_match(self::SENSITIVE, (string) $key) === 1) {
                $out[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $out[$key] = self::redact($value);
            } elseif (is_string($value)) {
                // Scrub credential-looking values hiding under innocent keys.
                $out[$key] = preg_replace(
                    ['/Bearer\s+\S+/i', '/(token|secret|password|api[_-]?key)=[^&\s]+/i'],
                    ['Bearer [redacted]', '$1=[redacted]'],
                    $value
                );
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
