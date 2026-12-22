<?php

declare(strict_types=1);

namespace PakPay\PakPay\Exceptions;

/**
 * Thrown when a gateway rejects a request, returns an error response, or is
 * misconfigured (missing credentials, unreachable endpoint, etc.).
 */
class GatewayException extends PakPayException
{
    /**
     * Create an exception for a missing/empty configuration value.
     *
     * @param string $gateway The gateway key (e.g. "jazzcash").
     * @param string $key     The configuration key that is missing.
     */
    public static function missingConfig(string $gateway, string $key): self
    {
        return new self(
            "Missing required configuration [{$key}] for gateway [{$gateway}]. Set it in config/pakpay.php or the matching .env value.",
            gatewayName: $gateway,
            errorCode: 'missing_config',
        );
    }

    /**
     * Create an exception describing a gateway error response.
     *
     * The gateway response code and the HTTP status are separate fields:
     * pass $httpStatus explicitly when the error came from an HTTP response
     * whose code is not the status itself (for example errorCode
     * "rate_limited" with httpStatus 429). For backward compatibility, when
     * no $httpStatus is given and $code is a plausible HTTP status (three
     * digits, 100 to 599), it is also reported as the HTTP status, because
     * existing callers pass the status as the code. A gateway code such as
     * "0014" or "000" is never reported as an HTTP status.
     *
     * @param string $gateway The gateway key.
     * @param string $message The human-readable error message.
     * @param string|null $code The gateway-specific response code, if any.
     * @param int|null $httpStatus The HTTP status, when known.
     */
    public static function fromResponse(
        string $gateway,
        string $message,
        ?string $code = null,
        ?int $httpStatus = null
    ): self {
        $suffix = $code !== null ? " (code: {$code})" : '';

        if ($httpStatus === null && $code !== null && preg_match('/^[1-5][0-9][0-9]$/', $code) === 1) {
            $httpStatus = (int) $code;
        }

        return new self(
            "[{$gateway}] {$message}{$suffix}",
            gatewayName: $gateway,
            errorCode: $code,
            httpStatus: $httpStatus,
        );
    }
}
