<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use LogicException;

/**
 * Read-only property access for DTOs on every supported PHP version
 * (readonly properties need PHP 8.1; this package supports 8.0).
 * Properties are private; reads go through __get, writes are refused so an
 * amount can never change after the request/result was created.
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
}
