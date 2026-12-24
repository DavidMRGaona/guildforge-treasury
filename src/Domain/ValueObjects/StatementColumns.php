<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\StatementColumn;

/**
 * Which column of the sheets of a bank holds what, by the text of their headers: chosen once for
 * each account, and found again wherever the bank puts them.
 */
final readonly class StatementColumns
{
    public const int MAX_TEXTS = 3;

    /**
     * @param  array<string, list<string>>  $headers  by StatementColumn, in its order
     */
    private function __construct(private array $headers) {}

    /**
     * @param  array<array-key, mixed>  $headers  lists of texts by StatementColumn; blank ones are none
     *
     * @throws InvalidArgumentException without a day, or without the one way to tell an amount
     */
    public static function fromArray(array $headers): self
    {
        $kept = [];

        foreach (StatementColumn::cases() as $column) {
            $texts = array_values(array_filter((array) ($headers[$column->value] ?? []), static fn (mixed $text): bool => is_string($text) && trim($text) !== ''));

            if (count($texts) > ($column === StatementColumn::Text ? self::MAX_TEXTS : 1)) {
                throw new InvalidArgumentException('Too many columns for one thing');
            }

            if ($texts !== []) {
                $kept[$column->value] = $texts;
            }
        }

        $has = static fn (StatementColumn $column): bool => isset($kept[$column->value]);
        $isApart = $has(StatementColumn::Charge) && $has(StatementColumn::Credit);

        if (! $has(StatementColumn::Day) || $has(StatementColumn::Amount) === $isApart || ($has(StatementColumn::Charge) xor $has(StatementColumn::Credit))) {
            throw new InvalidArgumentException('A statement has a day, and an amount or else a charge and a credit');
        }

        $all = array_merge(...array_values($kept));

        if (count(array_unique($all)) !== count($all)) {
            throw new InvalidArgumentException('A column holds one thing');
        }

        return new self($kept);
    }

    public function of(StatementColumn $column): ?string
    {
        return $this->headers[$column->value][0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function texts(): array
    {
        return $this->headers[StatementColumn::Text->value] ?? [];
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return array_merge(...array_values($this->headers));
    }

    /**
     * @return array<string, list<string>>
     */
    public function toArray(): array
    {
        return $this->headers;
    }
}
