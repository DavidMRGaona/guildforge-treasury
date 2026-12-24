<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;
use UnexpectedValueException;

/**
 * Reads figures as they were stored, and never guesses: what is missing or is something else is an
 * error, not a zero
 */
final readonly class StoredFigures
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(private array $data) {}

    public function text(string $key): string
    {
        $value = $this->data[$key] ?? null;

        return is_string($value) ? $value : throw $this->unexpected($key);
    }

    public function textOrNull(string $key): ?string
    {
        return $this->isNull($key) ? null : $this->text($key);
    }

    public function number(string $key): int
    {
        $value = $this->data[$key] ?? null;

        return is_int($value) ? $value : throw $this->unexpected($key);
    }

    public function numberOrNull(string $key): ?int
    {
        return $this->isNull($key) ? null : $this->number($key);
    }

    public function money(string $key): Money
    {
        return Money::fromCents($this->number($key));
    }

    public function moneyOrNull(string $key): ?Money
    {
        return $this->isNull($key) ? null : $this->money($key);
    }

    public function part(string $key): self
    {
        $value = $this->data[$key] ?? null;

        return is_array($value) ? new self($value) : throw $this->unexpected($key);
    }

    /**
     * @template T
     *
     * @param  callable(self): T  $read
     * @return list<T>
     */
    public function each(string $key, callable $read): array
    {
        $value = $this->data[$key] ?? null;

        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->unexpected($key);
        }

        return array_map(fn (mixed $row): mixed => $read(is_array($row) ? new self($row) : throw $this->unexpected($key)), $value);
    }

    /**
     * There, and said to be nothing
     */
    private function isNull(string $key): bool
    {
        return array_key_exists($key, $this->data) && $this->data[$key] === null;
    }

    private function unexpected(string $key): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf('The stored accounts do not say "%s" as expected', $key));
    }
}
