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
 */
class DuplicatePaymentException extends PakPayException
{
    public static function make(string $gateway, string $action): self
    {
        return new self(
            "[{$gateway}] Duplicate {$action} refused: this idempotency key / order id was already used. "
            . 'Check the first attempt with status() before trying again with a new key.'
        );
    }
}
