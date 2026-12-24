<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * One thing the association has or owes at the end of a year
 */
final readonly class BalanceItem
{
    /**
     * @param  string  $name  what it was called then
     * @param  string|null  $detail  the year something pending is of; none for one of the opening, nor for anything else
     * @param  string|null  $id  of the account, category, pending or grant it is
     */
    public function __construct(
        public BalanceSection $section,
        public string $name,
        public Money $amount,
        public ?string $detail = null,
        public ?string $id = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['section' => $this->section->value, 'name' => $this->name, 'cents' => $this->amount->cents, 'detail' => $this->detail, 'id' => $this->id];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self(BalanceSection::from($data->text('section')), $data->text('name'), $data->money('cents'), $data->textOrNull('detail'), $data->textOrNull('id'));
    }
}
