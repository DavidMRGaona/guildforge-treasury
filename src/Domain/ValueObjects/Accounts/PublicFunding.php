<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Whether what was received in grants may make the association publish certain things about itself
 * (Spanish Law 19/2013 on transparency, article 3.b). It only asks to look at it: the treasury does
 * not know which grants are public. It is looked at both as it came in and as it counts in the
 * result, each over its own total: a grant may come in the year after it is income.
 */
final readonly class PublicFunding
{
    /** More than this in a year, whatever the rest of the income */
    public const int ALWAYS_OVER_CENTS = 10_000_000;

    /** This part of the income, in percent… */
    public const int SHARE = 40;

    /** …when it is this much at least */
    public const int SHARE_FROM_CENTS = 500_000;

    /**
     * @param  Money  $received  what came in of grants in the year
     * @param  Money  $collected  all the income that came in in it
     * @param  Money  $imputed  what grants count for in its result
     * @param  Money  $income  all the income of its result
     */
    public function __construct(
        public Money $received,
        public Money $collected,
        public Money $imputed,
        public Money $income,
    ) {}

    public function mayApply(): bool
    {
        return $this->isMuch($this->received, $this->collected) || $this->isMuch($this->imputed, $this->income);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['received_cents' => $this->received->cents, 'collected_cents' => $this->collected->cents, 'imputed_cents' => $this->imputed->cents, 'income_cents' => $this->income->cents];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self($data->money('received_cents'), $data->money('collected_cents'), $data->money('imputed_cents'), $data->money('income_cents'));
    }

    private function isMuch(Money $grants, Money $all): bool
    {
        return $grants->cents > self::ALWAYS_OVER_CENTS
            || ($grants->cents >= self::SHARE_FROM_CENTS && $grants->cents * 100 >= $all->cents * self::SHARE);
    }
}
