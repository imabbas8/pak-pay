<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use DateTimeImmutable;
use Illuminate\Support\Arr;
use JsonSerializable;

/**
 * Immutable result of a refund() operation.
 */
final class RefundResult implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param bool                 $success      Whether the refund was accepted.
     * @param string               $transactionId The original transaction id that was refunded.
     * @param string|null          $refundId     The gateway refund reference, if issued.
     * @param int|null             $amount       Refunded amount in paisa.
     * @param string|null          $gatewayCode  The raw gateway response code.
     * @param string|null          $message      Human-readable gateway message.
     * @param array<string, mixed> $raw          The full raw gateway payload for auditing.
     */
    public function __construct(
        private bool $success,
        private string $transactionId,
        private ?string $refundId = null,
        private ?int $amount = null,
        private ?string $gatewayCode = null,
        private ?string $message = null,
        private array $raw = [],
        private ?string $gateway = null,
        private ?DateTimeImmutable $createdAt = null,
    ) {
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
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
     * The refund as a plain array (for logging or persisting against the order).
     * fromArray() reads these exact keys back.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'transaction_id' => $this->transactionId,
            'refund_id' => $this->refundId,
            'amount' => $this->amount,
            'gateway_code' => $this->gatewayCode,
            'message' => $this->message,
            'raw' => $this->raw,
            'gateway' => $this->gateway,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
        ];
    }

    /**
     * Rebuild a refund result from the array toArray() produced, for
     * example one persisted against the order. Reads the exact toArray()
     * keys, including created_at. Values a database hands back are
     * tolerated: success as 0/1, amount as a numeric string, numeric ids
     * as integers. Anything else throws a ValidationException naming the
     * field.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            success: self::dtoBoolField($data, 'success', 'RefundResult', required: true),
            transactionId: self::dtoStringField($data, 'transaction_id', 'RefundResult', required: true, allowInt: true),
            refundId: self::dtoStringField($data, 'refund_id', 'RefundResult', allowInt: true),
            amount: self::dtoIntField($data, 'amount', 'RefundResult'),
            gatewayCode: self::dtoStringField($data, 'gateway_code', 'RefundResult', allowInt: true),
            message: self::dtoStringField($data, 'message', 'RefundResult'),
            raw: self::dtoRawField($data, 'RefundResult'),
            gateway: self::dtoStringField($data, 'gateway', 'RefundResult'),
            createdAt: self::dtoCreatedAtField($data, 'RefundResult'),
        );
    }
}
