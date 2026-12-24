<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use DateTimeImmutable;
use Illuminate\Support\Arr;
use JsonSerializable;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Support\Redactor;

/**
 * Immutable result of a refund() operation.
 */
/**
 * @property-read bool $success
 * @property-read string $transactionId
 * @property-read ?string $refundId
 * @property-read ?int $amount
 * @property-read ?string $gatewayCode
 * @property-read ?string $message
 * @property-read array $raw
 * @property-read ?string $gateway
 * @property-read ?DateTimeImmutable $createdAt
 */
final class RefundResult implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param  bool  $success  Whether the refund was accepted.
     * @param  string  $transactionId  The original transaction id that was refunded.
     * @param  string|null  $refundId  The gateway refund reference, if issued.
     * @param  int|null  $amount  Refunded amount in paisa.
     * @param  string|null  $gatewayCode  The raw gateway response code.
     * @param  string|null  $message  Human-readable gateway message.
     * @param  array<string, mixed>  $raw  The full raw gateway payload for auditing.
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
        if ($amount !== null && $amount < 0) {
            throw new ValidationException('RefundResult amount must not be negative.');
        }
        $this->createdAt = $createdAt ?? new DateTimeImmutable;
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
            'raw' => Redactor::redact($this->raw),
            'gateway' => $this->gateway,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
        ];
    }
}
