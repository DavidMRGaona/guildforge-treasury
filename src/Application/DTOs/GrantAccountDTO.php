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

    /** A prize above 300 € is subject to withholding of the income tax */
    public const int PRIZE_NOTICE_CENTS = 30_000;

    /**
     * @param  list<GrantExpenseDTO>  $expenses  of the activity, and what of others is of the grant, by category and day
     * @param  SettlementDTO  $settlement  of the activity, without the money given back
     * @param  array<string, Money>  $otherIncome  of the activity and of no grant, by category
     * @param  list<OtherGrantDTO>  $otherGrants  granted for the same activity
     * @param  list<GrantMovementDTO>  $movements  what came in of it and what was given back, by day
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
    ) {}

    public function cost(): Money
    {
        return Money::sum(array_map(static fn (GrantExpenseDTO $expense): Money => $expense->cost(), $this->expenses));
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
            $this->about(GrantNotice::PaidLate, static fn (GrantExpenseDTO $expense): bool => $grant->justifyBy instanceof DateTimeImmutable && $expense->paidOn->format('Y-m-d') > $grant->justifyBy->format('Y-m-d')),
            $this->about(GrantNotice::IssuedOutside, static fn (GrantExpenseDTO $expense): bool => array_any($expense->vouchers->vouchers, static fn (Voucher $voucher): bool => $voucher->issuedOn instanceof DateTimeImmutable
                && (($grant->runsFrom instanceof DateTimeImmutable && $voucher->issuedOn < $grant->runsFrom) || ($grant->runsUntil instanceof DateTimeImmutable && $voucher->issuedOn > $grant->runsUntil)))),
            $this->about(GrantNotice::OtherActivity, static fn (GrantExpenseDTO $expense): bool => ! $expense->isOfActivity),
            $this->about(GrantNotice::Incomplete, static fn (GrantExpenseDTO $expense): bool => ! $expense->isComplete()),
            // Every voucher is a link until it may hold its file
            $this->about(GrantNotice::OnlyLinks, static fn (GrantExpenseDTO $expense): bool => $expense->vouchers->vouchers !== []),
            $this->about(GrantNotice::BigPrize, static fn (GrantExpenseDTO $expense): bool => $expense->isPrize && $expense->amount->cents > self::PRIZE_NOTICE_CENTS),
        ];

        return array_values(array_filter($notices));
    }

    /**
     * While it goes on nobody knows what the activity will cost, so it is compared with its budget, and
     * with nothing when it has none
     */
    private function overCost(string $today): ?GrantNoticeDTO
    {
        $cost = $this->cost();
        $isGoingOn = $this->grant->status === GrantStatus::Granted
            && (! $this->grant->runsUntil instanceof DateTimeImmutable || $this->grant->runsUntil->format('Y-m-d') >= $today);
        if ($isGoingOn) {
            $planned = $this->settlement->planned(CategoryType::Expense);
            if (! $planned instanceof Money) {
                return null;
            }
            $cost = $planned->cents > $cost->cents ? $planned : $cost;
        }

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
