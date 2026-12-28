<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\SiteBrandingServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Application\DTOs\GrantExpenseDTO;
use Modules\Treasury\Application\DTOs\GrantMovementDTO;
use Modules\Treasury\Application\DTOs\OtherGrantDTO;
use Modules\Treasury\Application\DTOs\SettlementLineDTO;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Infrastructure\Export\ExportSheet;

/**
 * How the account of a grant reads: on the sheet to print and in the workbook, both with the same
 * parts in the order of the article 75.2 of the RD 887/2006
 */
final class GrantAccountTexts
{
    /**
     * What it is about: label and value, those with nothing to say left out
     *
     * @return list<array{string, string|Money|DateTimeImmutable}>
     */
    public static function facts(GrantAccountDTO $account): array
    {
        $grant = $account->grant;
        $facts = [
            [self::text('beneficiary'), app(SiteBrandingServiceInterface::class)->siteName()],
            [self::field('granter'), $grant->granter],
            [self::field('reference'), $grant->reference],
            [self::field('activity'), $account->activity],
            [self::field('purpose'), $grant->purpose],
            [self::field('granted'), $grant->granted],
            [self::field('granted_on'), $grant->grantedOn],
            [self::field('runs_from'), $grant->runsFrom],
            [self::field('runs_until'), $grant->runsUntil],
            [self::field('justify_by'), $grant->justifyBy],
        ];

        return array_values(array_filter($facts, static fn (array $fact): bool => $fact[1] !== null));
    }

    /**
     * The expenses by category, each with what it adds up to
     *
     * @return list<array{category: string, expenses: list<GrantExpenseDTO>, cost: Money, shared: Money}>
     */
    public static function byCategory(GrantAccountDTO $account): array
    {
        $groups = [];
        foreach ($account->expenses as $expense) {
            $groups[$expense->categoryId][] = $expense;
        }

        return array_values(array_map(static fn (array $expenses): array => [
            'category' => $expenses[0]->category,
            'expenses' => $expenses,
            'cost' => Money::sum(array_map(static fn (GrantExpenseDTO $expense): Money => $expense->cost(), $expenses)),
            'shared' => Money::sum(array_map(static fn (GrantExpenseDTO $expense): Money => $expense->shared, $expenses)),
        ], $groups));
    }

    /**
     * The same detail of every voucher of an expense, a line for each and in their order, so those of
     * one are told side by side; null without vouchers
     *
     * @param  callable(Voucher): ?string  $detail
     */
    private static function ofVouchers(GrantExpenseDTO $expense, callable $detail): ?string
    {
        return $expense->vouchers->vouchers === [] ? null : implode("\n", array_map(static fn (Voucher $voucher): string => $detail($voucher) ?? self::text('unsaid'), $expense->vouchers->vouchers));
    }

    /**
     * What is said of an expense without vouchers
     */
    public static function noVoucher(GrantExpenseDTO $expense): string
    {
        return self::text(match (true) {
            $expense->lostItsVouchers() => 'forgotten_voucher',
            $expense->isReversal => 'reversal',
            default => 'no_voucher',
        });
    }

    /**
     * What is said of an expense that does not say who was paid, on paper: it may have said it until its period ended
     */
    public static function noCreditor(GrantExpenseDTO $expense): string
    {
        return self::text($expense->forgottenVouchers === null ? 'unsaid' : 'unsaid_or_forgotten');
    }

    /**
     * What came in and nobody has said of which grant; null when there is nothing of it
     */
    public static function unshared(GrantAccountDTO $account): ?string
    {
        return $account->unshared->isPositive() ? self::text('unshared', ['amount' => TreasuryTexts::money($account->unshared)]) : null;
    }

    /**
     * What was spent before the first fiscal year, whose detail the treasury does not have; null when there was nothing
     */
    public static function spentBefore(GrantAccountDTO $account): ?string
    {
        return $account->figures->spentBefore->isPositive() ? GrantBeforeTexts::text('by_hand', $account->figures->spentBefore) : null;
    }

    /**
     * What came in and was given back: the day, what it is, the concept and how much
     *
     * @return list<array{?DateTimeImmutable, string, string, Money}>
     */
    public static function movements(GrantAccountDTO $account): array
    {
        return array_map(static fn (GrantMovementDTO $movement): array => [
            $movement->on,
            TreasuryTexts::text('grants.shares.kinds.'.$movement->kind->value),
            $movement->on instanceof DateTimeImmutable ? $movement->concept : GrantBeforeTexts::text($movement->kind->value),
            $movement->amount,
        ], $account->movements);
    }

    /**
     * What else pays for the activity, by where it comes from: what was granted, what came in and what was given back
     *
     * @return list<array{string, ?Money, Money, ?Money}>
     */
    public static function otherFunds(GrantAccountDTO $account): array
    {
        return [
            ...array_map(static fn (OtherGrantDTO $other): array => [$other->label, $other->figures->granted, $other->figures->received, $other->figures->repaid], $account->otherGrants),
            ...array_map(static fn (string $source, Money $amount): array => [$source, null, $amount, null], array_keys($account->otherIncome), array_values($account->otherIncome)),
        ];
    }

    /**
     * What those add up to
     *
     * @return array{Money, Money, Money}
     */
    public static function otherFundsTotal(GrantAccountDTO $account): array
    {
        $rows = self::otherFunds($account);
        $sum = static fn (int $column): Money => Money::sum(array_map(static fn (array $row): Money => $row[$column] instanceof Money ? $row[$column] : Money::zero(), $rows));

        return [$sum(1), $sum(2), $sum(3)];
    }

    public static function fileName(GrantAccountDTO $account): string
    {
        return Str::limit(Str::slug(self::title($account)), 100, '');
    }

    public static function title(GrantAccountDTO $account): string
    {
        return Str::ucfirst(self::text('file')).' '.$account->grant->label();
    }

    /**
     * @return non-empty-list<ExportSheet>
     */
    public static function sheets(GrantAccountDTO $account): array
    {
        $settlement = $account->settlement;
        $totals = array_map(static fn (CategoryType $type): array => [
            self::text('totals.'.$type->value), $settlement->planned($type), $settlement->actual($type),
            $settlement->planned($type) instanceof Money ? $settlement->actual($type)->minus($settlement->planned($type)) : null,
        ], [CategoryType::Income, CategoryType::Expense]);

        return [
            new ExportSheet(self::text('sheets.grant'), [], self::facts($account)),
            new ExportSheet(self::text('sheets.report'), [], array_map(
                static fn (string $paragraph): array => [$paragraph],
                preg_split('/\R+/u', $account->grant->report ?? self::text('no_report'), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            )),
            self::expenses($account),
            $settlement->budget instanceof Budget
                ? new ExportSheet(self::text('sheets.deviations'), array_map(self::column(...), ['category', 'planned', 'actual', 'difference']), array_map(
                    static fn (SettlementLineDTO $line): array => [$line->name, $line->planned, $line->actual, $line->difference()],
                    $settlement->lines,
                ), $totals)
                : new ExportSheet(self::text('sheets.deviations'), [], [[self::text('no_budget')]]),
            self::otherFunds($account) === []
                ? new ExportSheet(self::text('sheets.other_funds'), [], [[self::text('no_other_funds')]])
                : new ExportSheet(self::text('sheets.other_funds'), array_map(self::column(...), ['source', 'granted', 'received', 'repaid']), self::otherFunds($account), [[self::text('total'), ...self::otherFundsTotal($account)]]),
            new ExportSheet(self::text('sheets.movements'), array_map(self::column(...), ['on', 'kind', 'concept', 'amount']), self::movements($account), self::summary($account)),
        ];
    }

    private static function expenses(GrantAccountDTO $account): ExportSheet
    {
        $before = self::spentBefore($account) === null ? [] : [[self::spentBefore($account)]];

        if ($account->expenses === []) {
            return new ExportSheet(self::text('sheets.expenses'), [], [[self::text('no_expenses')], ...$before]);
        }

        return new ExportSheet(
            self::text('sheets.expenses'),
            array_map(self::column(...), ['category', 'creditor', 'document', 'issued_on', 'tax_id', 'paid_on', 'concept', 'amount', 'cost', 'shared']),
            array_map(static fn (GrantExpenseDTO $expense): array => [
                $expense->category,
                $expense->creditor,
                self::ofVouchers($expense, static fn (Voucher $voucher): ?string => $voucher->documentNumber) ?? self::noVoucher($expense),
                self::ofVouchers($expense, static fn (Voucher $voucher): ?string => $voucher->issuedOn?->format('d/m/Y')),
                self::ofVouchers($expense, static fn (Voucher $voucher): ?string => $voucher->issuerTaxId),
                $expense->paidOn,
                $expense->isOfActivity ? $expense->concept : self::text('elsewhere', ['concept' => $expense->concept]),
                $expense->amount,
                $expense->cost(),
                $expense->shared,
            ], $account->expenses),
            [[self::text('total'), null, null, null, null, null, null, null, $account->cost(), $account->shared()], ...$before],
        );
    }

    /**
     * What came in, was spent and is left, as the last lines of its movements
     *
     * @return list<list<string|Money|null>>
     */
    private static function summary(GrantAccountDTO $account): array
    {
        $figures = $account->figures;

        return [
            [self::field('received'), null, null, $figures->received],
            [self::field('pending'), null, null, $figures->pending()],
            [self::field('spent'), null, null, $figures->spent],
            [self::field('repaid'), null, null, $figures->repaid],
            [self::field('left'), null, null, $figures->left()],
            ...self::unshared($account) === null ? [] : [[self::unshared($account)]],
        ];
    }

    private static function column(string $key): string
    {
        return self::text('columns.'.$key);
    }

    private static function field(string $key): string
    {
        return TreasuryTexts::text('grants.fields.'.$key);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.account.'.$key, $replace);
    }
}
