<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Whether what was received in grants may make the association publish certain things about itself
 * (Spanish Law 19/2013 on transparency, article 3.b). It only asks to look at it: the treasury does
 * not know which grants are public.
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
     * @param  Money  $income  all the income of the year
     */
    public function __construct(
        public Money $received,
        public Money $income,
    ) {}

    public function mayApply(): bool
    {
        return $this->received->cents > self::ALWAYS_OVER_CENTS
            || ($this->received->cents >= self::SHARE_FROM_CENTS && $this->received->cents * 100 >= $this->income->cents * self::SHARE);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['received_cents' => $this->received->cents, 'income_cents' => $this->income->cents];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self($data->money('received_cents'), $data->money('income_cents'));
    }
}
