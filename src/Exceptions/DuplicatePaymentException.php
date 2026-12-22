<?php

declare(strict_types=1);

namespace PakPay\PakPay\Exceptions;

/**
 * Thrown when the same charge, refund or hosted checkout is submitted again
 * with an idempotency key (or order id) that was already claimed.
 *
 * This is a money-safety stop, not a gateway failure: the first attempt may
 * already have taken (or refunded) the money, so the repeat is refused
 * before it reaches the gateway. Reconcile the first attempt with status()
 * instead of retrying blindly.
 *
 * gateway() is the gateway key, errorCode() is the stable code
 * "duplicate_payment", and action() is the refused action.
 */
class DuplicatePaymentException extends PakPayException
{
    public function __construct(
        string $message = '',
        ?string $gatewayName = null,
        ?string $errorCode = null,
        ?int $httpStatus = null,
        ?\Throwable $previous = null,
        private ?string $action = null,
    ) {
        parent::__construct(
            $message,
            $gatewayName,
            $errorCode ?? 'duplicate_payment',
            $httpStatus,
            $previous
        );
    }

    /** The refused action (e.g. "charge", "refund", "checkout"), when known. */
    public function action(): ?string
    {
        return $this->action;
    }

    public static function make(string $gateway, string $action): self
    {
        return new self(
            "[{$gateway}] Duplicate {$action} refused: this idempotency key / order id was already used. "
            . 'Check the first attempt with status() before trying again with a new key.',
            gatewayName: $gateway,
            errorCode: 'duplicate_payment',
            action: $action,
        );
    }
}
