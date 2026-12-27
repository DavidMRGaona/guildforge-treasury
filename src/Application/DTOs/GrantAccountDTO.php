<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;

/**
 * What a grant is justified with, as the ledger says now: the «cuenta justificativa simplificada»
 * of the article 75 of the RD 887/2006. Every expense of the activity is in it, not only those paid
 * with the grant, since that is what the article asks for.
 */
final readonly class GrantAccountDTO
{
    /** The article 75.1 leaves the simplified account for grants below 60.000 € */
    public const int SIMPLIFIED_BELOW_CENTS = 6_000_000;

    /**
     * Prizes are left out of the withholding of the income tax up to 300 € (article 75.3.f of the RD
     * 439/2007). The payment on account of one that is a thing is worked out over what it cost and a
     * fifth more (article 105.1). No rule says that the limit is looked at over that larger amount: it
     * is only in case it is, so it is told from 250 € on.
     */
    public const int PRIZE_NOTICE_CENTS = 25_000;

    /**
     * @param  list<GrantExpenseDTO>  $expenses  of the activity, and what of others is of the grant, by category and day
     * @param  SettlementDTO  $settlement  of the activity, whose expenses add up to cost()
     * @param  array<string, Money>  $otherIncome  of the activity and of none of its grants, by category
     * @param  list<OtherGrantDTO>  $otherGrants  granted for the same activity
     * @param  list<GrantMovementDTO>  $movements  what came in of it and what was given back, by day
     * @param  Money  $unshared  what came in for the activity as money of a grant, and nobody has said of which
     * @param  Money  $spentElsewhere  what the other grants of the activity pay of expenses that are not of it
     */
    public function __construct(
        public Grant $grant,
        public string $activity,
        public GrantFiguresDTO $figures,
        public array $expenses,
        public SettlementDTO $settlement,
        public array $otherIncome,
        public array $otherGrants,
        public array $movements,
        public Money $unshared,
        public Money $spentElsewhere,
    ) {}

    public function cost(): Money
    {
        return Money::sum(array_map(static fn (GrantExpenseDTO $expense): Money => $expense->cost(), $this->expenses));
    }

    /**
     * What the expenses told add up to of it. What was spent before the first fiscal year is in none.
     */
    public function shared(): Money
    {
        return $this->figures->spent->minus($this->figures->spentBefore);
    }

    /**
     * What else pays for the activity: other grants from the day they are granted, less what of them was
     * given back, and the rest of its income
     */
    public function otherFunds(): Money
    {
        return Money::sum([
            ...array_values($this->otherIncome),
            ...array_map(static fn (OtherGrantDTO $other): Money => self::kept($other->figures), $this->otherGrants),
        ]);
    }

    /**
     * What is told about it, that day. Nothing before it is granted nor once nothing else is expected
     * of it.
     *
     * @return list<GrantNoticeDTO>
     */
    public function notices(DateTimeImmutable $today): array
    {
        $grant = $this->grant;
        if (! $grant->status->wasGranted() || $grant->status->isOver()) {
            return [];
        }

        $isWaiting = $grant->status === GrantStatus::Granted;
        $day = $today->format('Y-m-d');
        $granted = $grant->granted ?? Money::zero();
        $notices = [
            $isWaiting && $grant->justifyBy instanceof DateTimeImmutable && $grant->justifyBy->format('Y-m-d') < $day ? new GrantNoticeDTO(GrantNotice::DeadlinePassed) : null,
            $isWaiting && ! $grant->justifyBy instanceof DateTimeImmutable ? new GrantNoticeDTO(GrantNotice::NoDeadline) : null,
            $granted->cents >= self::SIMPLIFIED_BELOW_CENTS ? new GrantNoticeDTO(GrantNotice::TooBig) : null,
            $this->figures->spent->cents > $granted->cents ? new GrantNoticeDTO(GrantNotice::OverGranted, amount: $this->figures->spent, limit: $granted) : null,
            $this->overCost($day),
            $this->unshared->isPositive() ? new GrantNoticeDTO(GrantNotice::UnsharedIncome, amount: $this->unshared) : null,
            $this->about(GrantNotice::PaidLate, static fn (GrantExpenseDTO $expense): bool => $grant->justifyBy instanceof DateTimeImmutable && $expense->paidOn->format('Y-m-d') > $grant->justifyBy->format('Y-m-d')),
            $this->about(GrantNotice::IssuedOutside, static fn (GrantExpenseDTO $expense): bool => array_any($expense->vouchers->vouchers, static fn (Voucher $voucher): bool => $voucher->issuedOn instanceof DateTimeImmutable
                && (($grant->runsFrom instanceof DateTimeImmutable && $voucher->issuedOn < $grant->runsFrom) || ($grant->runsUntil instanceof DateTimeImmutable && $voucher->issuedOn > $grant->runsUntil)))),
            $this->about(GrantNotice::OtherActivity, static fn (GrantExpenseDTO $expense): bool => ! $expense->isOfActivity),
            $this->about(GrantNotice::Incomplete, static fn (GrantExpenseDTO $expense): bool => ! $expense->isComplete()),
            $this->about(GrantNotice::OnlyLinks, static fn (GrantExpenseDTO $expense): bool => $expense->vouchers->anyWithoutFile()),
            $this->about(GrantNotice::BigPrize, static fn (GrantExpenseDTO $expense): bool => $expense->isPrize && $expense->amount->cents > self::PRIZE_NOTICE_CENTS),
        ];

        return array_values(array_filter($notices));
    }

    /**
     * While it goes on nobody knows what the activity will cost, so it is compared with its budget, and
     * with nothing when it has none. Without an end, it is over when it had to be justified. What its
     * grants pay of expenses of others is a cost they are given for too, which no budget of the
     * activity has. What its grants had paid before the first fiscal year it cost as well, though no
     * expense tells it.
     */
    private function overCost(string $today): ?GrantNoticeDTO
    {
        $ownCost = Money::sum(array_map(static fn (GrantExpenseDTO $expense): Money => $expense->isOfActivity ? $expense->cost() : Money::zero(), $this->expenses));
        $elsewhere = $this->cost()->minus($ownCost)->plus($this->spentElsewhere);
        $ownCost = Money::sum([$ownCost, $this->figures->spentBefore, ...array_map(static fn (OtherGrantDTO $other): Money => $other->figures->spentBefore, $this->otherGrants)]);
        $until = $this->grant->runsUntil ?? $this->grant->justifyBy;
        if ($this->grant->status === GrantStatus::Granted && (! $until instanceof DateTimeImmutable || $until->format('Y-m-d') >= $today)) {
            $planned = $this->settlement->planned(CategoryType::Expense);
            if (! $planned instanceof Money) {
                return null;
            }
            $ownCost = $planned->cents > $ownCost->cents ? $planned : $ownCost;
        }

        $cost = $ownCost->plus($elsewhere);
        $funds = self::kept($this->figures)->plus($this->otherFunds());

        return $funds->cents > $cost->cents ? new GrantNoticeDTO(GrantNotice::OverCost, amount: $funds, limit: $cost) : null;
    }

    /**
     * About the expenses that are still of the grant
     *
     * @param  callable(GrantExpenseDTO): bool  $which
     */
    private function about(GrantNotice $kind, callable $which): ?GrantNoticeDTO
    {
        $expenses = array_values(array_filter($this->expenses, static fn (GrantExpenseDTO $expense): bool => $expense->sharedLeft->isPositive() && $which($expense)));

        return $expenses === [] ? null : new GrantNoticeDTO($kind, $expenses);
    }

    /**
     * What a grant gives, less what of it was given back
     */
    private static function kept(GrantFiguresDTO $figures): Money
    {
        return ($figures->granted ?? Money::zero())->minus($figures->repaid);
    }
}
