<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use DateTimeImmutable;
use Illuminate\Support\Arr;
use JsonSerializable;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\PaymentMismatchException;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Support\Redactor;

/**
 * Immutable result of a charge() or verifyCallback() operation.
 */
/**
 * @property-read bool $success
 * @property-read string $state
 * @property-read ?string $transactionId
 * @property-read ?string $orderId
 * @property-read ?int $amount
 * @property-read ?string $gatewayCode
 * @property-read ?string $message
 * @property-read array $raw
 * @property-read ?string $gateway
 * @property-read ?DateTimeImmutable $createdAt
 * @property-read bool $duplicate
 * @property-read ?string $currency
 */
final class PaymentResult implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param  bool  $success  True ONLY when funds were captured (state PAID).
     *                         An accepted-but-unfinished payment (e.g. an OTP
     *                         was issued, state PROCESSING) has success=false:
     *                         the money has not arrived yet. Use isPaid().
     * @param  string  $state  Normalised payment state (a PaymentState::* constant).
     * @param  string|null  $transactionId  The gateway transaction id, if issued.
     * @param  string|null  $orderId  The merchant order id this result belongs to.
     * @param  int|null  $amount  Captured amount in paisa, if known.
     * @param  string|null  $gatewayCode  The raw gateway response code.
     * @param  string|null  $message  Human-readable gateway message.
     * @param  array<string, mixed>  $raw  The full raw gateway payload for auditing.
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
        private bool $duplicate = false,
        private ?string $currency = null,
    ) {
        if (! in_array($state, PaymentState::all(), true)) {
            throw new ValidationException("PaymentResult state [{$state}] is not a valid PaymentState.");
        }
        if ($amount !== null && $amount < 0) {
            throw new ValidationException('PaymentResult amount must not be negative.');
        }
        $this->currency = $currency !== null && trim($currency) !== '' ? strtoupper(trim($currency)) : null;
        $this->createdAt = $createdAt ?? new DateTimeImmutable;
    }

    /**
     * Convenience: was the payment captured successfully?
     */
    public function isPaid(): bool
    {
        return $this->success && PaymentState::isSuccessful($this->state);
    }

    /**
     * True when this exact signed callback/IPN was already delivered once.
     * Gateways re-deliver until they get a 200, so a duplicate is returned
     * (not thrown) for you to acknowledge — but NEVER fulfil twice:
     * check isDuplicate() (and your order state) before acting.
     */
    public function isDuplicate(): bool
    {
        return $this->duplicate;
    }

    /** @return array<string, mixed> The full raw gateway payload, for reconciliation/auditing. */
    public function rawPayload(): array
    {
        return $this->raw;
    }

    /** One value from the raw payload, dot notation: rawValue('data.tracker'). */
    public function rawValue(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->raw, $key, $default);
    }

    /**
     * Does this result pay exactly the order and amount you expected?
     *
     * A verified signature proves the callback is authentic, not that it
     * pays your order. Check this before fulfilling anything.
     */
    public function matches(string $orderId, int $amount, ?string $currency = null): bool
    {
        return $this->orderId !== null
            && $this->orderId === $orderId
            && $this->amount !== null
            && $this->amount === $amount
            && ($currency === null || $this->currency === null || $this->currency === strtoupper(trim($currency)));
    }

    /**
     * The same check as matches(), as a guard: returns this result when it
     * matches, throws when it does not.
     *
     * @throws PaymentMismatchException
     */
    public function assertMatches(string $orderId, int $amount, ?string $currency = null): self
    {
        if (! $this->matches($orderId, $amount, $currency)) {
            throw PaymentMismatchException::make($orderId, $this->orderId, $amount, $this->amount);
        }

        return $this;
    }


    /**
     * Rebuild from a toArray() array (queue payload, stored payment log).
     * Validation is the same as the constructor: a bad state or a negative
     * amount throws instead of silently becoming a result.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (! array_key_exists('success', $data) || ! is_bool($data['success'])) {
            throw new ValidationException('PaymentResult::fromArray success (bool) is required.');
        }
        $state = self::arrayString($data, 'state', 'PaymentResult');
        if ($state === null || $state === '') {
            throw new ValidationException('PaymentResult::fromArray state is required.');
        }

        return new self(
            success: $data['success'],
            state: $state,
            transactionId: self::arrayString($data, 'transaction_id', 'PaymentResult'),
            orderId: self::arrayString($data, 'order_id', 'PaymentResult'),
            amount: self::arrayAmount($data, 'PaymentResult'),
            gatewayCode: self::arrayString($data, 'gateway_code', 'PaymentResult'),
            message: self::arrayString($data, 'message', 'PaymentResult'),
            raw: self::arrayRaw($data, 'PaymentResult'),
            gateway: self::arrayString($data, 'gateway', 'PaymentResult'),
            createdAt: self::arrayCreatedAt($data, 'PaymentResult'),
            duplicate: (bool) ($data['duplicate'] ?? false),
            currency: self::arrayString($data, 'currency', 'PaymentResult'),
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
            // Redacted: toArray() is what gets logged/persisted. The full
            // payload stays available via rawPayload() / rawValue().
            'raw' => Redactor::redact($this->raw),
            'gateway' => $this->gateway,
            'currency' => $this->currency,
            'duplicate' => $this->duplicate,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
        ];
    }
}
