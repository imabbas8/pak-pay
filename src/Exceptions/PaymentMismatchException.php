<?php

declare(strict_types=1);

namespace PakPay\PakPay\Exceptions;

/**
 * Thrown when a verified callback does not match the order it was expected
 * to pay — a different order id, a different amount, or a missing value.
 *
 * A valid signature proves the payload is authentic; it does not prove the
 * right amount was paid for the right order. This exception is that second
 * check failing, and the order must not be fulfilled.
 */
class PaymentMismatchException extends PakPayException
{
    public static function make(
        string $expectedOrderId,
        ?string $actualOrderId,
        int $expectedAmount,
        ?int $actualAmount
    ): self {
        return new self(sprintf(
            'Payment does not match the expected order: expected order [%s] amount [%d] paisa, '
            . 'gateway reported order [%s] amount [%s] paisa. Do not fulfil this order.',
            $expectedOrderId,
            $expectedAmount,
            $actualOrderId ?? 'missing',
            $actualAmount === null ? 'missing' : (string) $actualAmount
        ));
    }
}
