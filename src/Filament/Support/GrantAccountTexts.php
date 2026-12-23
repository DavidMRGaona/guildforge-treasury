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
     * A detail of every voucher of an expense, one per line; null when none says it
     *
     * @param  callable(Voucher): ?string  $detail
     */
    public static function ofVouchers(GrantExpenseDTO $expense, callable $detail): ?string
    {
        $details = array_values(array_unique(array_filter(array_map($detail, $expense->vouchers->vouchers), static fn (?string $said): bool => $said !== null)));

        return $details === [] ? null : implode("\n", $details);
    }

    public static function documents(GrantExpenseDTO $expense): ?string
    {
        return self::ofVouchers($expense, static fn (Voucher $voucher): ?string => $voucher->documentNumber);
    }

    public static function issuedOn(GrantExpenseDTO $expense): ?string
    {
        return self::ofVouchers($expense, static fn (Voucher $voucher): ?string => $voucher->issuedOn?->format('d/m/Y'));
    }

    public static function taxIds(GrantExpenseDTO $expense): ?string
    {
        return self::ofVouchers($expense, static fn (Voucher $voucher): ?string => $voucher->issuerTaxId);
    }

    public static function fileName(GrantAccountDTO $account): string
    {
        return Str::limit(Str::slug(self::text('file').' '.$account->grant->label()), 100, '');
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
            new ExportSheet(self::text('sheets.expenses'), array_map(self::column(...), ['category', 'creditor', 'tax_id', 'document', 'issued_on', 'paid_on', 'concept', 'amount', 'cost', 'shared']), array_map(
                static fn (GrantExpenseDTO $expense): array => [
                    $expense->category, $expense->creditor, self::taxIds($expense), self::documents($expense), self::issuedOn($expense), $expense->paidOn,
                    $expense->isOfActivity ? $expense->concept : self::text('elsewhere', ['concept' => $expense->concept]), $expense->amount, $expense->cost(), $expense->shared,
                ],
                $account->expenses,
            ), [[self::text('total'), null, null, null, null, null, null, null, $account->cost(), $account->figures->spent]]),
            $settlement->budget instanceof Budget
                ? new ExportSheet(self::text('sheets.deviations'), array_map(self::column(...), ['category', 'planned', 'actual', 'difference']), array_map(
                    static fn (SettlementLineDTO $line): array => [$line->name, $line->planned, $line->actual, $line->difference()],
                    $settlement->lines,
                ), $totals)
                : new ExportSheet(self::text('sheets.deviations'), [], [[self::text('no_budget')]]),
            new ExportSheet(self::text('sheets.other_funds'), array_map(self::column(...), ['source', 'granted', 'received']), [
                ...array_map(static fn (OtherGrantDTO $other): array => [$other->label, $other->figures->granted, $other->figures->received], $account->otherGrants),
                ...array_map(static fn (string $source, Money $amount): array => [$source, null, $amount], array_keys($account->otherIncome), array_values($account->otherIncome)),
            ]),
            new ExportSheet(self::text('sheets.movements'), array_map(self::column(...), ['on', 'kind', 'concept', 'amount']), array_map(
                static fn (GrantMovementDTO $movement): array => [$movement->on, TreasuryTexts::text('grants.shares.kinds.'.$movement->kind->value), $movement->concept, $movement->amount],
                $account->movements,
            ), self::summary($account)),
        ];
    }

    /**
     * What came in, was spent and is left, as the last lines of its movements
     *
     * @return list<array{string, null, null, Money}>
     */
    private static function summary(GrantAccountDTO $account): array
    {
        $figures = $account->figures;

        return [
            [self::field('received'), null, null, $figures->received],
            [self::field('spent'), null, null, $figures->spent],
            [self::field('repaid'), null, null, $figures->repaid],
            [self::field('left'), null, null, $figures->left()],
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
