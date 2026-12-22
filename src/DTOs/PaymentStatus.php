<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use DateTimeImmutable;
use Illuminate\Support\Arr;
use JsonSerializable;

use PakPay\PakPay\Enums\PaymentState;

/**
 * Immutable snapshot of a transaction's current status, returned by status().
 */
final class PaymentStatus implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param string               $state        Normalised payment state (a PaymentState::* constant).
     * @param string               $transactionId The gateway transaction id queried.
     * @param int|null             $amount       Amount in paisa, if reported.
     * @param string|null          $gatewayCode  The raw gateway status code.
     * @param string|null          $message      Human-readable gateway message.
     * @param array<string, mixed> $raw          The full raw gateway payload for auditing.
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
    ) {
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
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
     * fromArray() reads these exact keys back.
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
            'raw' => $this->raw,
            'gateway' => $this->gateway,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
        ];
    }

    /**
     * Rebuild a status from the array toArray() produced, for example one
     * stored in a reconciliation record. Reads the exact toArray() keys,
     * including created_at. Values a database hands back are tolerated:
     * amount as a numeric string, numeric ids as integers. Anything else
     * throws a ValidationException naming the field.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            state: self::dtoStringField($data, 'state', 'PaymentStatus', required: true),
            transactionId: self::dtoStringField($data, 'transaction_id', 'PaymentStatus', required: true, allowInt: true),
            amount: self::dtoIntField($data, 'amount', 'PaymentStatus'),
            gatewayCode: self::dtoStringField($data, 'gateway_code', 'PaymentStatus', allowInt: true),
            message: self::dtoStringField($data, 'message', 'PaymentStatus'),
            raw: self::dtoRawField($data, 'PaymentStatus'),
            gateway: self::dtoStringField($data, 'gateway', 'PaymentStatus'),
            createdAt: self::dtoCreatedAtField($data, 'PaymentStatus'),
        );
    }
}
