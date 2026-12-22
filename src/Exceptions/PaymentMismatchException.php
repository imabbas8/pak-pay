<?php

declare(strict_types=1);

namespace PakPay\PakPay\Exceptions;

/**
 * Thrown when a verified callback does not match the order it was expected
 * to pay: a different order id, a different amount, or a missing value.
 *
 * A valid signature proves the payload is authentic; it does not prove the
 * right amount was paid for the right order. This exception is that second
 * check failing, and the order must not be fulfilled.
 *
 * The expected and actual order ids and amounts (in paisa) are available as
 * structured fields, so a handler can log or alert on the exact mismatch
 * without parsing the message. gateway() is the gateway key when known and
 * errorCode() is the stable code "payment_mismatch".
 */
class PaymentMismatchException extends PakPayException
{
    public function __construct(
        string $message = '',
        ?string $gatewayName = null,
        ?string $errorCode = null,
        ?int $httpStatus = null,
        ?\Throwable $previous = null,
        private ?string $expectedOrderId = null,
        private ?string $actualOrderId = null,
        private ?int $expectedAmount = null,
        private ?int $actualAmount = null,
    ) {
        parent::__construct(
            $message,
            $gatewayName,
            $errorCode ?? 'payment_mismatch',
            $httpStatus,
            $previous
        );
    }

    /** The order id the merchant expected to be paid. */
    public function expectedOrderId(): ?string
    {
        return $this->expectedOrderId;
    }

    /** The order id the gateway reported, or null when it reported none. */
    public function actualOrderId(): ?string
    {
        return $this->actualOrderId;
    }

    /** The amount the merchant expected, in paisa. */
    public function expectedAmount(): ?int
    {
        return $this->expectedAmount;
    }

    /** The amount the gateway reported, in paisa, or null when missing. */
    public function actualAmount(): ?int
    {
        return $this->actualAmount;
    }

    public static function make(
        string $expectedOrderId,
        ?string $actualOrderId,
        int $expectedAmount,
        ?int $actualAmount,
        ?string $gateway = null
    ): self {
        return new self(
            sprintf(
                'Payment does not match the expected order: expected order [%s] amount [%d] paisa, '
                . 'gateway reported order [%s] amount [%s] paisa. Do not fulfil this order.',
                $expectedOrderId,
                $expectedAmount,
                $actualOrderId ?? 'missing',
                $actualAmount === null ? 'missing' : (string) $actualAmount
            ),
            gatewayName: $gateway,
            errorCode: 'payment_mismatch',
            expectedOrderId: $expectedOrderId,
            actualOrderId: $actualOrderId,
            expectedAmount: $expectedAmount,
            actualAmount: $actualAmount,
        );
    }
}
