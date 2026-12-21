<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use DateTimeImmutable;
use JsonSerializable;

use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\PaymentMismatchException;

/**
 * Immutable result of a charge() or verifyCallback() operation.
 */
final class PaymentResult implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param bool                 $success      True ONLY when funds were captured (state PAID).
     *                                           An accepted-but-unfinished payment (e.g. an OTP
     *                                           was issued, state PROCESSING) has success=false:
     *                                           the money has not arrived yet. Use isPaid().
     * @param string               $state        Normalised payment state (a PaymentState::* constant).
     * @param string|null          $transactionId The gateway transaction id, if issued.
     * @param string|null          $orderId      The merchant order id this result belongs to.
     * @param int|null             $amount       Captured amount in paisa, if known.
     * @param string|null          $gatewayCode  The raw gateway response code.
     * @param string|null          $message      Human-readable gateway message.
     * @param array<string, mixed> $raw          The full raw gateway payload for auditing.
     */
    public function __construct(
        private bool $success,
        private string $state,
        private ?string $transactionId = null,
        private ?string $orderId = null,
        private ?int $amount = null,
        private ?string $gatewayCode = null,
        private ?string $message = null,
        private array $raw = [],
        private ?string $gateway = null,
        private ?DateTimeImmutable $createdAt = null,
    ) {
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
    }

    /**
     * Convenience: was the payment captured successfully?
     */
    public function isPaid(): bool
    {
        return $this->success && PaymentState::isSuccessful($this->state);
    }

    /**
     * Does this result pay exactly the order and amount you expected?
     *
     * A verified signature proves the callback is authentic, not that it
     * pays your order. Check this before fulfilling anything.
     */
    public function matches(string $orderId, int $amount): bool
    {
        return $this->orderId !== null
            && $this->orderId === $orderId
            && $this->amount !== null
            && $this->amount === $amount;
    }

    /**
     * The same check as matches(), as a guard: returns this result when it
     * matches, throws when it does not.
     *
     * @throws PaymentMismatchException
     */
    public function assertMatches(string $orderId, int $amount): self
    {
        if (! $this->matches($orderId, $amount)) {
            throw PaymentMismatchException::make($orderId, $this->orderId, $amount, $this->amount);
        }

        return $this;
    }

    /**
     * The result as a plain array — what you persist against the order or write
     * to your payment log after verifying a callback.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'state' => $this->state,
            'transaction_id' => $this->transactionId,
            'order_id' => $this->orderId,
            'amount' => $this->amount,
            'gateway_code' => $this->gatewayCode,
            'message' => $this->message,
            'raw' => $this->raw,
            'gateway' => $this->gateway,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
        ];
    }
}
