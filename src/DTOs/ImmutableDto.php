<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use DateTimeImmutable;
use DateTimeInterface;
use LogicException;
use PakPay\PakPay\Exceptions\ValidationException;

/**
 * Read-only property access for DTOs on every supported PHP version
 * (readonly properties need PHP 8.1; this package supports 8.0).
 * Properties are private; reads go through __get, writes are refused so an
 * amount can never change after the request/result was created.
 *
 * Also holds the field readers the result DTOs share in fromArray(), so a
 * stored toArray() payload reads back with the same validation and error
 * messages whichever DTO it belongs to. Stored values are tolerated the
 * way a database or JSON column hands them back: booleans as 0/1, amounts
 * as numeric strings, numeric ids as integers. Anything else is a
 * ValidationException naming the field, never a silent drop or a
 * TypeError from the constructor.
 */
trait ImmutableDto
{
    public function __get(string $name): mixed
    {
        $vars = get_object_vars($this);
        if (array_key_exists($name, $vars)) {
            return $vars[$name];
        }
        throw new LogicException('Undefined property ' . static::class . '::$' . $name);
    }

    public function __isset(string $name): bool
    {
        $vars = get_object_vars($this);
        return isset($vars[$name]);
    }

    public function __set(string $name, mixed $value): void
    {
        throw new LogicException(static::class . ' is immutable: $' . $name . ' cannot be changed after creation.');
    }

    /** @return array<string, mixed> */
    abstract public function toArray(): array;

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function dtoBoolField(array $data, string $field, string $label, bool $required, ?bool $default = null): ?bool
    {
        $value = $data[$field] ?? null;

        if ($value === null) {
            if ($required) {
                throw new ValidationException("{$label} {$field} is required and must be a boolean.");
            }

            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1) {
            return $value === 1;
        }

        if (is_string($value) && in_array(strtolower(trim($value)), ['0', '1', 'true', 'false'], true)) {
            return in_array(strtolower(trim($value)), ['1', 'true'], true);
        }

        throw new ValidationException(
            "{$label} {$field} must be a boolean, got " . get_debug_type($value) . '.'
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function dtoStringField(array $data, string $field, string $label, bool $required = false, bool $allowInt = false): ?string
    {
        $value = $data[$field] ?? null;

        if ($value === null) {
            if ($required) {
                throw new ValidationException("{$label} {$field} is required and must be a string.");
            }

            return null;
        }

        if (is_string($value) || ($allowInt && is_int($value))) {
            return (string) $value;
        }

        throw new ValidationException(
            "{$label} {$field} must be a string, got " . get_debug_type($value) . '.'
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function dtoIntField(array $data, string $field, string $label): ?int
    {
        $value = $data[$field] ?? null;

        if ($value === null) {
            return null;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        if (is_int($value)) {
            return $value;
        }

        throw new ValidationException(
            "{$label} {$field} must be an integer, got " . get_debug_type($value) . '.'
        );
    }

    /**
     * @param  array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function dtoRawField(array $data, string $label): array
    {
        $value = $data['raw'] ?? null;

        if ($value === null) {
            return [];
        }

        if (! is_array($value)) {
            throw new ValidationException(
                "{$label} raw must be an array, got " . get_debug_type($value) . '.'
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function dtoCreatedAtField(array $data, string $label): ?DateTimeImmutable
    {
        $value = $data['created_at'] ?? null;

        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return new DateTimeImmutable(trim($value));
            } catch (\Exception $e) {
                throw new ValidationException(
                    "{$label} created_at is not a readable date and time: [{$value}]."
                );
            }
        }

        throw new ValidationException(
            "{$label} created_at must be a date and time string, got " . get_debug_type($value) . '.'
        );
    }
}
