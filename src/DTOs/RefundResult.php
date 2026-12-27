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
     * Rebuild from a toArray() array (queue payload, stored refund log).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (! array_key_exists('success', $data) || ! is_bool($data['success'])) {
            throw new ValidationException('RefundResult::fromArray success (bool) is required.');
        }
        $transactionId = self::arrayString($data, 'transaction_id', 'RefundResult');
        if ($transactionId === null || $transactionId === '') {
            throw new ValidationException('RefundResult::fromArray transaction_id is required.');
        }

        return new self(
            success: $data['success'],
            transactionId: $transactionId,
            refundId: self::arrayString($data, 'refund_id', 'RefundResult'),
            amount: self::arrayAmount($data, 'RefundResult'),
            gatewayCode: self::arrayString($data, 'gateway_code', 'RefundResult'),
            message: self::arrayString($data, 'message', 'RefundResult'),
            raw: self::arrayRaw($data, 'RefundResult'),
            gateway: self::arrayString($data, 'gateway', 'RefundResult'),
            createdAt: self::arrayCreatedAt($data, 'RefundResult'),
        );
    }

    /** @param array<string, mixed> $data */
    private static function arrayAmount(array $data, string $dto): ?int
    {
        $amount = $data['amount'] ?? null;
        if ($amount === null) {
            return null;
        }
        if (is_int($amount)) {
            return $amount;
        }
        if (is_string($amount) && preg_match('/^-?\d+$/', trim($amount)) === 1) {
            return (int) trim($amount);
        }

        throw new ValidationException("{$dto}::fromArray amount must be an integer (in paisa) or null.");
    }

    /** @param array<string, mixed> $data */
    private static function arrayString(array $data, string $key, string $dto): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value) && ! is_int($value)) {
            throw new ValidationException("{$dto}::fromArray {$key} must be a string or null.");
        }

        return (string) $value;
    }

    /** @param array<string, mixed> $data */
    private static function arrayCreatedAt(array $data, string $dto): ?DateTimeImmutable
    {
        $value = $data['created_at'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        if (! is_string($value)) {
            throw new ValidationException("{$dto}::fromArray created_at must be a date string or null.");
        }
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable) {
            throw new ValidationException("{$dto}::fromArray created_at [{$value}] is not a valid date.");
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function arrayRaw(array $data, string $dto): array
    {
        $raw = $data['raw'] ?? [];
        if (! is_array($raw)) {
            throw new ValidationException("{$dto}::fromArray raw must be an array.");
        }

        return $raw;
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
