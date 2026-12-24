<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * What is told with the accounts of a year («memoria»): a text, and what the inventory is worth,
 * which is only told and is no part of the balance sheet
 */
final readonly class AnnualReport
{
    public const int TEXT_MAX_LENGTH = 20_000;

    public const int REFERENCE_MAX_LENGTH = 200;

    public ?string $text;

    public ?string $inventoryReference;

    /**
     * @param  string|null  $inventoryReference  where that value comes from
     *
     * @throws InvalidArgumentException when a text is too long, the value is below zero or past the cap, or
     *                                  there is a reference to no value
     */
    public function __construct(
        ?string $text = null,
        public ?Money $inventoryValue = null,
        ?string $inventoryReference = null,
    ) {
        $this->text = $this->clean($text, self::TEXT_MAX_LENGTH);
        $this->inventoryReference = $this->clean($inventoryReference, self::REFERENCE_MAX_LENGTH);

        if ($inventoryValue instanceof Money && ($inventoryValue->isNegative() || ! $inventoryValue->isWithinCap())) {
            throw new InvalidArgumentException('What the inventory is worth is zero or more, and up to the cap');
        }

        if ($this->inventoryReference !== null && ! $inventoryValue instanceof Money) {
            throw new InvalidArgumentException('A reference is of some value');
        }
    }

    /**
     * What tells whether somebody changed it since it was read
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([$this->text, $this->inventoryValue?->cents, $this->inventoryReference]));
    }

    /**
     * @return list<FieldChange>
     */
    public function changesTo(self $after): array
    {
        $cents = static fn (?Money $amount): ?string => $amount instanceof Money ? (string) $amount->cents : null;

        return FieldChange::real([
            new FieldChange('annual_report', $this->text, $after->text),
            new FieldChange('inventory_value', $cents($this->inventoryValue), $cents($after->inventoryValue)),
            new FieldChange('inventory_reference', $this->inventoryReference, $after->inventoryReference),
        ]);
    }

    private function clean(?string $text, int $maxLength): ?string
    {
        $text = CatalogueName::normalise((string) $text);

        if (mb_strlen($text) > $maxLength) {
            throw new InvalidArgumentException('A text of the report is longer than it may be');
        }

        return $text === '' ? null : $text;
    }
}
