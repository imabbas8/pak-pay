<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use JsonSerializable;
use PakPay\PakPay\Exceptions\ValidationException;

/**
 * Immutable value object describing the paying customer.
 *
 * Note: no raw card data is ever held here. CNIC, when present, is only the
 * last 6 digits as required by certain wallet APIs (e.g. JazzCash pp_CNIC).
 */
/**
 * @property-read ?string $name
 * @property-read ?string $email
 * @property-read ?string $mobile
 * @property-read ?string $cnicLast6
 */
final class Customer implements JsonSerializable
{
    use ImmutableDto;

    /**
     * @param  string|null  $name  Customer full name.
     * @param  string|null  $email  Customer email address.
     * @param  string|null  $mobile  Mobile number (MSISDN), e.g. "03019680302".
     * @param  string|null  $cnicLast6  Last 6 digits of the customer CNIC, if required by the gateway.
     */
    public function __construct(
        private ?string $name = null,
        private ?string $email = null,
        private ?string $mobile = null,
        private ?string $cnicLast6 = null,
    ) {
        $this->name = self::cleanText($name, 'name');
        $this->email = self::cleanEmail($email);
        $this->mobile = self::normaliseMobile($mobile);
        $this->cnicLast6 = self::cleanCnic($cnicLast6);
    }

    private static function cleanText(?string $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new ValidationException("Customer {$field} must not contain control characters.");
        }

        return $value;
    }

    private static function cleanEmail(?string $email): ?string
    {
        $email = self::cleanText($email, 'email');

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException("Customer email is not a valid email address: [{$email}].");
        }

        return $email;
    }

    /**
     * Normalise a Pakistani mobile number to the local 03XXXXXXXXX form the
     * gateways expect: +92301..., 92301... and 0092301... all become 0301...
     */
    private static function normaliseMobile(?string $mobile): ?string
    {
        if ($mobile === null || trim($mobile) === '') {
            return null;
        }

        $digits = preg_replace('/[\s\-()]/', '', trim($mobile)) ?? '';

        if (str_starts_with($digits, '+92')) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '0092')) {
            $digits = '0'.substr($digits, 4);
        } elseif (str_starts_with($digits, '92') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        }

        if (preg_match('/^03\d{9}$/', $digits) !== 1) {
            throw new ValidationException(
                "Customer mobile must be a Pakistani mobile number like 03019680302, got [{$mobile}]."
            );
        }

        return $digits;
    }

    private static function cleanCnic(?string $cnicLast6): ?string
    {
        if ($cnicLast6 === null || trim($cnicLast6) === '') {
            return null;
        }

        $cnicLast6 = trim($cnicLast6);

        if (preg_match('/^\d{6}$/', $cnicLast6) !== 1) {
            throw new ValidationException('Customer cnicLast6 must be exactly the last 6 digits of the CNIC.');
        }

        return $cnicLast6;
    }

    /**
     * The customer as a plain array, using the same keys {@see fromArray()} reads.
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'email' => $this->email,
            'mobile' => $this->mobile,
            'cnic_last6' => $this->cnicLast6,
        ];
    }

    /**
     * Build a Customer from an associative array.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: self::stringField($data, 'name'),
            email: self::stringField($data, 'email'),
            mobile: self::stringField($data, 'mobile', allowInt: true),
            cnicLast6: self::stringField($data, 'cnic_last6', allowInt: true),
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
            "Customer {$field} must be a string, got ".get_debug_type($value).'.'
        );
    }
}
