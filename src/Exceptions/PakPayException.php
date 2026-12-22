<?php

declare(strict_types=1);

namespace PakPay\PakPay\Exceptions;

use Exception;

/**
 * Base exception for every error raised by the PakPay package.
 *
 * Catch this type to handle any PakPay failure generically; catch a more
 * specific subclass to react to a particular failure mode.
 */
class PakPayException extends Exception
{
    public function __construct(
        string $message = '',
        private ?string $gatewayName = null,
        private ?string $errorCode = null,
        private ?int $httpStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The gateway this error came from, when known. */
    public function gateway(): ?string
    {
        return $this->gatewayName;
    }

    /**
     * Machine-readable error code: a stable PakPay code (for example
     * signature_mismatch, unsupported_flow, duplicate_payment,
     * payment_mismatch, missing_config, network_error, rate_limited) or
     * the gateway response code for a gateway error. Null only when no
     * code is known.
     */
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    /** HTTP status from the gateway, when the error was an HTTP response. */
    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
