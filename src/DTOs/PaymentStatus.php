<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use DateTimeImmutable;
use Illuminate\Support\Arr;
use JsonSerializable;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Support\Redactor;

/**
 * Immutable snapshot of a transaction's current status, returned by status().
 */
/**
 * @property-read string $state
 * @property-read string $transactionId
 * @property-read ?int $amount
 * @property-read ?string $gatewayCode
 * @property-read ?string $message
 * @property-read array $raw
 * @property-read ?string $gateway
 * @property-read ?DateTimeImmutable $createdAt
 * @property-read ?string $currency
 */
final class PaymentStatus implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param  string  $state  Normalised payment state (a PaymentState::* constant).
     * @param  string  $transactionId  The gateway transaction id queried.
     * @param  int|null  $amount  Amount in paisa, if reported.
     * @param  string|null  $gatewayCode  The raw gateway status code.
     * @param  string|null  $message  Human-readable gateway message.
     * @param  array<string, mixed>  $raw  The full raw gateway payload for auditing.
     */
    public function __construct(
        private string $state,
        private string $transactionId,
        private ?int $amount = null,
        private ?string $gatewayCode = null,
        private ?string $message = null,
        private array $raw = [],
        private ?string $gateway = null,
        private ?DateTimeImmutable $createdAt = null,
        private ?string $currency = null,
    ) {
        if (! in_array($state, PaymentState::all(), true)) {
            throw new ValidationException("PaymentStatus state [{$state}] is not a valid PaymentState.");
        }
        if ($amount !== null && $amount < 0) {
            throw new ValidationException('PaymentStatus amount must not be negative.');
        }
        $this->currency = $currency !== null && trim($currency) !== '' ? strtoupper(trim($currency)) : null;
        $this->createdAt = $createdAt ?? new DateTimeImmutable;
    }

    /**
     * Convenience: is the transaction in the PAID state?
     */
    public function isPaid(): bool
    {
        return PaymentState::isSuccessful($this->state);
    }

    /**
     * Whether the transaction has reached a state that will not change again.
     */
    public function isFinal(): bool
    {
        return PaymentState::isFinal($this->state);
    }

    /** @return array<string, mixed> The full raw gateway payload, for reconciliation/auditing. */
    public function rawPayload(): array
    {
        return $this->raw;
    }

    /** One value from the raw payload, dot notation: rawValue('data.state'). */
    public function rawValue(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->raw, $key, $default);
    }

    /**
     * The status as a plain array (for logging or reconciliation records).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'transaction_id' => $this->transactionId,
            'amount' => $this->amount,
            'gateway_code' => $this->gatewayCode,
            'message' => $this->message,
            'raw' => Redactor::redact($this->raw),
            'gateway' => $this->gateway,
            'currency' => $this->currency,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
        ];
    }
}
