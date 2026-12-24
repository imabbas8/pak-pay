<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use JsonSerializable;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Support\Money;

/**
 * Immutable value object describing a payment the merchant wants to collect.
 *
 * Amounts are always expressed in the smallest currency unit (paisa for PKR)
 * to avoid floating-point rounding errors. 1 PKR === 100.
 */
/**
 * @property-read int $amount
 * @property-read string $orderId
 * @property-read string $currency
 * @property-read ?string $description
 * @property-read ?Customer $customer
 * @property-read ?string $returnUrl
 * @property-read array $meta
 * @property-read ?string $idempotencyKey
 * @property-read ?string $cancelUrl
 * @property-read ?int $expiryMinutes
 */
final class PaymentRequest implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param  int  $amount  Amount in the smallest currency unit (paisa). Must be > 0.
     * @param  string  $orderId  Unique merchant order/reference id.
     * @param  string  $currency  ISO currency code. Pakistani gateways use "PKR".
     * @param  string|null  $description  Human-readable description shown to the customer.
     * @param  Customer|null  $customer  The paying customer.
     * @param  string|null  $returnUrl  Override for the gateway's configured return URL.
     * @param  array<string, mixed>  $meta  Arbitrary merchant metadata echoed back where supported.
     * @param  string|null  $idempotencyKey  Unique key for this payment attempt. A repeat
     *                                       charge/checkout with the same key is refused
     *                                       instead of moving money twice. Defaults to
     *                                       the order id when not given.
     */
    public function __construct(
        private int $amount,
        private string $orderId,
        private string $currency = 'PKR',
        private ?string $description = null,
        private ?Customer $customer = null,
        private ?string $returnUrl = null,
        private array $meta = [],
        private ?string $idempotencyKey = null,
        private ?string $cancelUrl = null,
        private ?int $expiryMinutes = null,
    ) {
        if ($amount <= 0) {
            throw new ValidationException('PaymentRequest amount must be a positive integer (in paisa).');
        }

        if (trim($orderId) === '') {
            throw new ValidationException('PaymentRequest orderId must not be empty.');
        }

        // Surrounding whitespace in an order id is invisible in a dashboard but
        // very visible in a signature, so normalise it before it is signed.
        $this->orderId = trim($orderId);

        $this->currency = strtoupper(trim($currency));

        $this->idempotencyKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : null;

        $this->description = $description !== null && trim($description) !== ''
            ? trim($description)
            : null;

        if ($this->description !== null && preg_match('/[\x00-\x1F\x7F]/', $this->description) === 1) {
            throw new ValidationException('PaymentRequest description must not contain control characters.');
        }

        $this->returnUrl = self::cleanReturnUrl($returnUrl);
        $this->cancelUrl = self::cleanReturnUrl($cancelUrl);

        if ($expiryMinutes !== null && $expiryMinutes <= 0) {
            throw new ValidationException('PaymentRequest expiryMinutes must be positive when given.');
        }

        if (preg_match('/^[A-Z]{3}$/', $this->currency) !== 1) {
            throw new ValidationException(
                "PaymentRequest currency must be a 3-letter ISO 4217 code, got [{$currency}]."
            );
        }
    }

    private static function cleanReturnUrl(?string $returnUrl): ?string
    {
        if ($returnUrl === null || trim($returnUrl) === '') {
            return null;
        }

        $returnUrl = trim($returnUrl);
        $scheme = strtolower((string) parse_url($returnUrl, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($returnUrl, PHP_URL_HOST));

        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test');

        if ($host === '' || ($scheme !== 'https' && ! ($scheme === 'http' && $isLocal))) {
            throw new ValidationException(
                'PaymentRequest returnUrl must be an https URL (http is only allowed for localhost in development).'
            );
        }

        return $returnUrl;
    }

    /**
     * The request as a plain array (for logging or persisting alongside an order).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'amount' => $this->amount,
            'order_id' => $this->orderId,
            'currency' => $this->currency,
            'description' => $this->description,
            'customer' => $this->customer?->toArray(),
            'return_url' => $this->returnUrl,
            'meta' => $this->meta,
            'idempotency_key' => $this->idempotencyKey,
            'cancel_url' => $this->cancelUrl,
            'expiry_minutes' => $this->expiryMinutes,
        ];
    }

    /**
     * The amount as a decimal string (e.g. 15000 paisa -> "150.00").
     *
     * Useful for gateways that expect a major-unit decimal amount.
     */
    public function amountAsDecimal(): string
    {
        return Money::paisaToDecimal($this->amount);
    }

    /**
     * Build a request from a rupee amount given as a decimal string, so
     * paisa/rupees mix-ups and float rounding never enter the amount:
     * PaymentRequest::fromRupees('499.99', 'ORDER-1') is 49999 paisa.
     */
    public static function fromRupees(string $rupees, string $orderId, ?Customer $customer = null): self
    {
        return new self(amount: Money::rupees($rupees), orderId: $orderId, customer: $customer);
    }

    /**
     * Build a PaymentRequest from an associative array.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $amount = $data['amount'] ?? null;

        if (is_string($amount) && preg_match('/^\d+$/', trim($amount)) === 1) {
            if (strlen(ltrim(trim($amount), '0')) > 15) {
                throw new ValidationException('PaymentRequest amount is too large.');
            }
            $amount = (int) trim($amount);
        }

        if (! is_int($amount)) {
            throw new ValidationException(
                'PaymentRequest amount must be an integer in paisa, got '.get_debug_type($amount).'.'
            );
        }

        $customer = $data['customer'] ?? null;

        if ($customer !== null && ! $customer instanceof Customer && ! is_array($customer)) {
            throw new ValidationException(
                'PaymentRequest customer must be a Customer or an array, got '.get_debug_type($customer).'.'
            );
        }

        $meta = $data['meta'] ?? [];

        if (! is_array($meta)) {
            throw new ValidationException(
                'PaymentRequest meta must be an array, got '.get_debug_type($meta).'.'
            );
        }

        return new self(
            amount: $amount,
            orderId: self::stringField($data, 'order_id', allowInt: true) ?? '',
            currency: self::stringField($data, 'currency') ?? 'PKR',
            description: self::stringField($data, 'description'),
            customer: $customer instanceof Customer
                ? $customer
                : (is_array($customer) ? Customer::fromArray($customer) : null),
            returnUrl: self::stringField($data, 'return_url'),
            meta: $meta,
            idempotencyKey: self::stringField($data, 'idempotency_key'),
            cancelUrl: self::stringField($data, 'cancel_url'),
            expiryMinutes: self::expiryField($data),
        );
    }

    /**
     * Expiry may arrive as an int or a digit string (form/JSON input);
     * anything else is rejected instead of being silently dropped.
     *
     * @param  array<string, mixed>  $data
     */
    private static function expiryField(array $data): ?int
    {
        $value = $data['expiry_minutes'] ?? null;

        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1
            && strlen(ltrim(trim($value), '0')) <= 9) {
            return (int) trim($value);
        }

        throw new ValidationException(
            'PaymentRequest expiry_minutes must be an integer, got '.get_debug_type($value).'.'
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function stringField(array $data, string $field, bool $allowInt = false): ?string
    {
        $value = $data[$field] ?? null;

        if ($value === null) {
            return null;
        }

        if (is_string($value) || ($allowInt && is_int($value))) {
            return (string) $value;
        }

        throw new ValidationException(
            "PaymentRequest {$field} must be a string, got ".get_debug_type($value).'.'
        );
    }
}
