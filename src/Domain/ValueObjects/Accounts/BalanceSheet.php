<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the association has, what it owes and what is its own at the end of a year. Both sides are
 * worked out apart, one from what there is and the other from the result, so that they agree says
 * something: when they do not, a figure is wrong and nothing is made up to hide it.
 */
final readonly class BalanceSheet
{
    /**
     * @param  list<BalanceItem>  $items
     * @param  Money  $socialFund  what was its own when the first year started
     * @param  Money  $earlierSurplus  what every earlier year added to it
     * @param  Money  $surplus  what this one adds
     */
    public function __construct(
        public array $items,
        public Money $socialFund,
        public Money $earlierSurplus,
        public Money $surplus,
    ) {}

    /**
     * @return list<BalanceItem>
     */
    public function of(BalanceSection $section): array
    {
        return array_values(array_filter($this->items, static fn (BalanceItem $item): bool => $item->section === $section));
    }

    public function total(BalanceSection $section): Money
    {
        return Money::sum(array_map(static fn (BalanceItem $item): Money => $item->amount, $this->of($section)));
    }

    public function assets(): Money
    {
        return $this->side(assets: true);
    }

    public function debts(): Money
    {
        return $this->side(assets: false);
    }

    public function netWorth(): Money
    {
        return $this->socialFund->plus($this->earlierSurplus)->plus($this->surplus);
    }

    /**
     * What it has less what it owes, over what is its own: nothing, or something is wrong
     */
    public function gap(): Money
    {
        return $this->assets()->minus($this->debts())->minus($this->netWorth());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (BalanceItem $item): array => $item->toArray(), $this->items),
            'social_fund_cents' => $this->socialFund->cents,
            'earlier_surplus_cents' => $this->earlierSurplus->cents,
            'surplus_cents' => $this->surplus->cents,
        ];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self($data->each('items', BalanceItem::fromArray(...)), $data->money('social_fund_cents'), $data->money('earlier_surplus_cents'), $data->money('surplus_cents'));
    }

    private function side(bool $assets): Money
    {
        return Money::sum(array_map($this->total(...), BalanceSection::of($assets)));
    }
}
