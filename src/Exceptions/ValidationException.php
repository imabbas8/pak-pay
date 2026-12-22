<?php

declare(strict_types=1);

namespace PakPay\PakPay\Exceptions;

/**
 * Invalid input detected before any gateway call.
 *
 * Part of the PakPayException family. errorCode() defaults to the stable
 * code "validation_error" unless a more specific code is given.
 */
class ValidationException extends PakPayException
{
    public function __construct(
        string $message = '',
        ?string $gatewayName = null,
        ?string $errorCode = null,
        ?int $httpStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $message,
            $gatewayName,
            $errorCode ?? 'validation_error',
            $httpStatus,
            $previous
        );
    }
}
