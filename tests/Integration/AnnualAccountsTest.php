<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\Accounts\ActivityOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\Accounts\CategoryResult;
use Modules\Treasury\Domain\ValueObjects\Accounts\CheckedBalance;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\PlannedCategory;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the accounts of a year say, worked out from the ledger. Amounts are told in euros.
 */
final class AnnualAccountsTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-31 10:00:00');
    }

    /**
     * The example the closing was designed with: two years, with something of everything
     */
    public function test_two_years_in_a_row_balance_and_each_says_what_was_its_own(): void
    {
        [$first, $bank, $received, $spent] = $this->exampleYear();
        $accounts = $this->shown($first);

        // Name, what the ledger says and what is adjusted
        $this->assertSame([
            ['Donaciones', 240_000, 12_000],
            ['Subvenciones de la actividad', 200_000, 10_000],
            ['Otros ingresos', -1_000, 0],
            ['Material y juegos', 210_000, 0],
            ['Alquiler del local', 180_000, 0],
            ['Suministros', 0, 9_000],
        ], $this->results($accounts));
        $this->assertSame([
            ['treasury', 'Banco', 319_000, null], ['deposits', 'Fianza', 60_000, null], ['loans', 'Préstamo', 60_000, null],
            ['receivables', 'Cuotas de diciembre', 12_000, '2026'], ['payables', 'Luz de diciembre', 9_000, '2026'],
            ['grants_unspent', 'Ayuntamiento · 2026/14', 50_000, null], ['grants_receivable', 'Ayuntamiento · 2026/20', 60_000, null],
        ], $this->items($accounts));
        $this->assertBalance($accounts, socialFund: 270_000, earlier: 0, surplus: 62_000);

        $this->assertSame(
            [['treasury', 'Banco', 320_000, null], ['deposits', 'Fianza', 60_000, null], ['loans', 'Préstamo', 100_000, null], ['receivables', 'Rifa', 15_000, null], ['payables', 'Imprenta', 25_000, null]],
            array_map(static fn (BalanceItem $item): array => [$item->section->value, $item->name, $item->amount->cents, $item->detail], $accounts->opening),
        );
        $this->assertSame(0, $accounts->openingBalance()->gap()->cents);

        $this->approved($first);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-12-31 10:00:00');
        $pendings = TreasuryPendingModel::query()->where('fiscal_year_id', $first->id)->where('origin', 'closing')->pluck('id', 'direction');
        $this->anEntry(EntryKind::Income, 10_000, '2027-01-10', settles: $pendings['receivable'], whole: true);
        $this->anEntry(EntryKind::Expense, 9_500, '2027-01-11', categoryId: $this->usual('Suministros'), settles: $pendings['payable'], whole: true);
        $this->anEntry(EntryKind::Expense, 50_000, '2027-02-01', categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($received, GrantShareKind::Repaid, 50_000)]);
        $this->anEntry(EntryKind::Income, 60_000, '2027-02-02', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($spent, GrantShareKind::Received, 60_000)]);
        $this->anEntry(EntryKind::Income, 250_000, '2027-03-01');
        $this->anEntry(EntryKind::Expense, 180_000, '2027-03-02');
        $accounts = $this->shown($second);

        $this->assertSame([], $accounts->opening);
        // What was given back was owed, and what came in had been income already
        $this->assertSame([
            ['Donaciones', 248_000, 0],
            ['Subvenciones de la actividad', 60_000, -60_000],
            ['Reintegro de subvenciones', 50_000, -50_000],
            ['Alquiler del local', 180_000, 0],
            ['Suministros', 500, 0],
        ], $this->results($accounts));
        $this->assertSame([['treasury', $bank->name->value, 399_500, null], ['deposits', 'Fianza', 60_000, null], ['loans', 'Préstamo', 60_000, null]], $this->items($accounts));
        $this->assertBalance($accounts, socialFund: 270_000, earlier: 62_000, surplus: 67_500);
    }

    public function test_the_year_before_is_worked_out_too_while_it_is_not_closed(): void
    {
        [$first] = $this->exampleYear();
        $second = app(FiscalYearServiceInterface::class)->openNext(null);

        $this->assertBalance($this->shown($second), socialFund: 270_000, earlier: 62_000, surplus: 0);

        // What changes in it afterwards is seen in the next one
        $this->anEntry(cents: 2_000, on: '2026-12-30');
        $this->assertBalance($this->shown($second), socialFund: 270_000, earlier: 60_000, surplus: 0);
        $this->assertBalance($this->shown($first), socialFund: 270_000, earlier: 0, surplus: 60_000);
    }

    public function test_what_is_given_up_counts_in_the_year_it_is_given_up_in(): void
    {
        [$first] = $this->exampleYear();
        $this->approved($first);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-06-01 10:00:00');
        $pendings = TreasuryPendingModel::query()->where('fiscal_year_id', $first->id)->where('origin', 'closing')->pluck('id', 'direction');
        $this->writeOff($pendings['receivable'], $second);
        $this->writeOff($pendings['payable'], $second, 'Otros ingresos', 'No la pidieron');
        $accounts = $this->shown($second);

        $this->assertSame([['Otros ingresos', 0, 9_000], ['Otros gastos', 0, 12_000]], $this->results($accounts));
        $this->assertBalance($accounts, socialFund: 270_000, earlier: 62_000, surplus: -3_000);
        // The first one keeps them as they were: what is copied is never asked again
        $this->assertContains(['receivables', 'Cuotas de diciembre', 12_000, '2026'], $this->items($this->shown($first)));
    }

    public function test_an_account_below_zero_is_a_debt(): void
    {
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);
        $year = $this->firstYear(opening: $this->opening([$bank->id => 10_000, $cash->id => 5_000]));
        $this->anEntry(cents: 13_000);

        $this->assertSame([['overdrafts', 'Banco', 3_000, null], ['treasury', 'Caja', 5_000, null]], $this->items($this->shown($year)));
        $this->assertBalance($this->shown($year), socialFund: 15_000, earlier: 0, surplus: -13_000);
    }

    public function test_a_grant_given_back_after_it_was_earned_costs_what_had_counted(): void
    {
        $bank = $this->anAccount();
        $first = $this->firstYear(opening: $this->opening([$bank->id => 0]));
        $grant = $this->aGrant();
        $grants = $this->usual('Subvenciones de la actividad');
        $this->anEntry(EntryKind::Income, 100_000, categoryId: $grants, grants: [$this->share($grant, GrantShareKind::Received, 100_000)]);
        $this->anEntry(EntryKind::Expense, 100_000, grants: [$this->share($grant, GrantShareKind::Spent, 100_000)]);
        $this->approved($first);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-06-01 10:00:00');
        $this->anEntry(EntryKind::Expense, 20_000, '2027-05-01', categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, 20_000)]);

        $this->assertSame([['Reintegro de subvenciones', 20_000, 0]], $this->results($this->shown($second)));
        $this->assertBalance($this->shown($second), socialFund: 0, earlier: 0, surplus: -20_000);
    }

    public function test_an_expense_still_to_be_paid_earns_its_grant_and_only_once(): void
    {
        $bank = $this->anAccount();
        $first = $this->firstYear(opening: $this->opening([$bank->id => 0]));
        $grant = $this->aGrant();
        $pending = $this->aPending($first, cents: 40_000, concept: 'Carpas', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, grantId: $grant->id);
        $accounts = $this->shown($first);

        $this->assertSame([['Subvenciones de la actividad', 0, 40_000], ['Material y juegos', 0, 40_000]], $this->results($accounts));
        $this->assertSame([['payables', 'Carpas', 40_000, '2026'], ['grants_receivable', 'Ayuntamiento · 2026/14', 40_000, null]], $this->items($accounts));
        $this->assertSame([40_000, 0], [$accounts->grants[0]->spent->cents, $accounts->grants[0]->received->cents]);

        $this->approved($first);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-06-01 10:00:00');
        $this->anEntry(EntryKind::Expense, 40_000, '2027-01-15', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, settles: $pending->id);
        $accounts = $this->shown($second);
        $this->assertSame([], $this->results($accounts));
        $this->assertSame([0, 40_000], [$accounts->grants[0]->spent->cents, $accounts->grants[0]->spentUntil->cents]);
        $this->assertBalance($accounts, socialFund: 0, earlier: 0, surplus: 0);
    }

    public function test_the_budget_and_the_activities_are_compared_with_what_counts(): void
    {
        $bank = $this->anAccount();
        $first = $this->firstYear(opening: $this->opening([$bank->id => 0]));
        $activity = $this->anActivity('Jornadas');
        $this->aDraft(BudgetOwner::fiscalYear($first->id), ['Donaciones' => 50_000, 'Alquiler del local' => 30_000]);
        $this->approveBudget($first);
        $this->aDraft(BudgetOwner::activity($activity->id), ['Suministros' => 20_000]);
        $this->fixBudget($activity);
        $this->anEntry(EntryKind::Income, 45_000);
        $pending = $this->aPending($first, activityId: $activity->id);
        $accounts = $this->shown($first);

        $this->assertSame([1, 'Acta 1/2026'], [$accounts->budget->version, $accounts->budget->minutes]);
        $this->assertSame([['Donaciones', 50_000, 45_000, 45_000], ['Alquiler del local', 30_000, 0, 0], ['Suministros', null, 9_000, 9_000]], $this->planned($accounts->budget->categories));
        $this->assertSame([['Suministros', 20_000, 9_000, 9_000]], $this->planned($accounts->activities[0]->outcome->categories));

        $this->approved($first);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-06-01 10:00:00');
        $this->anEntry(cents: 9_000, on: '2027-01-15', categoryId: $this->usual('Suministros'), activityId: $activity->id, settles: $pending->id);
        $this->assertFalse($this->activityOf($this->shown($second))->isOfYear());
        $this->anEntry(cents: 3_000, on: '2027-01-16', categoryId: $this->usual('Suministros'), activityId: $activity->id);

        $ofActivity = $this->activityOf($this->shown($second));
        $this->assertTrue($ofActivity->isOfYear());
        $this->assertSame([['Suministros', 20_000, 3_000, 12_000]], $this->planned($ofActivity->outcome->categories));
    }

    public function test_they_say_which_accounts_were_checked_and_what_came_in_grants(): void
    {
        [$first, $bank] = $this->exampleYear();
        $this->aCheck($bank, 318_000, '2026-12-31', 'Faltan 10 €');
        $accounts = $this->shown($first);

        $this->assertSame([['Banco', 319_000, 318_000]], array_map(static fn (CheckedBalance $check): array => [$check->name, $check->book->cents, $check->real?->cents], $accounts->checks));
        $this->assertSame([200_000, 461_000], [$accounts->publicFunding->received->cents, $accounts->publicFunding->income->cents]);
        $this->assertFalse($accounts->publicFunding->mayApply());
    }

    /**
     * 1.000 € granted, 1.200 € came in by mistake, 1.000 € spent and the 200 € over given back: it
     * paid for all that was spent and nobody owes anything
     */
    public function test_what_came_in_over_what_was_granted_and_was_given_back_changes_nothing(): void
    {
        [$first] = $this->anEmptyBank();
        $grant = $this->grantOf(100_000, '2026/14');
        $this->comesIn($grant, 120_000, '2026-03-01');
        $this->isSpentOn($grant, 100_000, '2026-04-01');
        $this->isGivenBack($grant, 20_000, '2026-05-01');
        $accounts = $this->shown($first);

        $this->assertSame([['Subvenciones de la actividad', 120_000, -20_000], ['Reintegro de subvenciones', 20_000, -20_000], ['Material y juegos', 100_000, 0]], $this->results($accounts));
        $this->assertSame([], $this->items($accounts));
        $this->assertBalance($accounts, socialFund: 0, earlier: 0, surplus: 0);
    }

    /**
     * 1.200 € granted, collected and spent in 2026. In 2027 it is cut to 1.000 € and 200 € are given
     * back: they are the loss of 2027, once, and nothing is left to give back
     */
    public function test_a_grant_cut_the_year_after_costs_what_was_given_back_once(): void
    {
        [$first] = $this->anEmptyBank();
        $grant = $this->grantOf(120_000, '2026/14');
        $this->comesIn($grant, 120_000, '2026-03-01');
        $this->isSpentOn($grant, 120_000, '2026-04-01');
        $this->assertBalance($this->shown($first), socialFund: 0, earlier: 0, surplus: 0);
        $second = $this->theFollowing($first);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['reference' => '2026/14', 'granted' => Money::fromCents(100_000), 'grantedOn' => new DateTimeImmutable('2026-02-01')]));
        $this->isGivenBack($grant, 20_000, '2027-05-01');
        $accounts = $this->shown($second);

        $this->assertSame([['Reintegro de subvenciones', 20_000, 0]], $this->results($accounts));
        $this->assertSame([['overdrafts', 'Banco', 20_000, null]], $this->items($accounts));
        $this->assertBalance($accounts, socialFund: 0, earlier: 0, surplus: -20_000);
    }

    /**
     * An invoice of a grant told as 1.200 € that is 900 € in the end: 900 € are spent, and the other
     * 300 € that came in are still to be spent
     */
    public function test_something_pending_paid_with_less_spends_what_was_paid(): void
    {
        [$first] = $this->anEmptyBank();
        $grant = $this->grantOf(120_000, '2026/14');
        $this->comesIn($grant, 120_000, '2026-03-01');
        $pending = $this->aPending($first, cents: 120_000, concept: 'Carpas', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, grantId: $grant->id);
        $this->assertBalance($this->shown($first), socialFund: 0, earlier: 0, surplus: 0);
        $second = $this->theFollowing($first);
        $this->anEntry(EntryKind::Expense, 90_000, '2027-01-15', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, settles: $pending->id, whole: true);
        $accounts = $this->shown($second);

        // It cost 300 € less than was told, and it is 300 € less of the grant
        $this->assertSame([['Subvenciones de la actividad', 0, -30_000], ['Material y juegos', -30_000, 0]], $this->results($accounts));
        $this->assertSame([['treasury', 'Banco', 30_000, null], ['grants_unspent', 'Ayuntamiento · 2026/14', 30_000, null]], $this->items($accounts));
        $this->assertSame([-30_000, 90_000], [$accounts->grants[0]->spent->cents, $accounts->grants[0]->spentUntil->cents]);
        $this->assertBalance($accounts, socialFund: 0, earlier: 0, surplus: 0);
    }

    /**
     * The same, and the payment is undone the year after: it is pending whole again
     */
    public function test_a_payment_of_something_pending_undone_leaves_it_as_it_was(): void
    {
        [$first] = $this->anEmptyBank();
        $grant = $this->grantOf(120_000, '2026/14');
        $pending = $this->aPending($first, cents: 120_000, concept: 'Carpas', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, grantId: $grant->id);
        $second = $this->theFollowing($first);
        $paid = $this->anEntry(EntryKind::Expense, 90_000, '2027-01-15', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, settles: $pending->id, whole: true);
        $third = $this->theFollowing($second);
        $this->reverse($paid->id, new ReversalDataDTO(new DateTimeImmutable('2028-02-01'), Money::fromCents(90_000), 'Contraasiento', 'No era esa factura'));
        $accounts = $this->shown($third);

        $this->assertSame([['payables', 'Carpas', 120_000, '2026'], ['grants_receivable', 'Ayuntamiento · 2026/14', 120_000, null]], $this->items($accounts));
        $this->assertSame([30_000, 120_000], [$accounts->grants[0]->spent->cents, $accounts->grants[0]->spentUntil->cents]);
        $this->assertSame([['Subvenciones de la actividad', 0, 30_000], ['Material y juegos', 30_000, 0]], $this->results($accounts));
        $this->assertBalance($accounts, socialFund: 0, earlier: 0, surplus: 0);
    }

    /**
     * 400 € pending of one grant, paid and shared to another: they are spent once, of the second
     */
    public function test_something_pending_paid_with_another_grant_is_spent_of_that_one_alone(): void
    {
        [$first] = $this->anEmptyBank();
        $one = $this->grantOf(40_000, '2026/14');
        $other = $this->editGrant($this->aGrant($one->activityId, reference: '2026/20')->id, $this->grantData($one->activityId, GrantStatus::Granted, ['reference' => '2026/20', 'granted' => Money::fromCents(40_000), 'grantedOn' => new DateTimeImmutable('2026-02-01')]));
        $pending = $this->aPending($first, cents: 40_000, concept: 'Carpas', categoryId: $this->usual('Material y juegos'), activityId: $one->activityId, grantId: $one->id);
        $this->assertBalance($this->shown($first), socialFund: 0, earlier: 0, surplus: 0);
        $second = $this->theFollowing($first);
        $this->anEntry(EntryKind::Expense, 40_000, '2027-01-15', categoryId: $this->usual('Material y juegos'), activityId: $one->activityId, grants: [$this->share($other, GrantShareKind::Spent, 40_000)], settles: $pending->id);
        $accounts = $this->shown($second);

        $this->assertSame([['overdrafts', 'Banco', 40_000, null], ['grants_receivable', 'Ayuntamiento · 2026/20', 40_000, null]], $this->items($accounts));
        $this->assertSame([['2026/14', -40_000, 0], ['2026/20', 40_000, 40_000]], array_map(static fn (GrantOutcome $grant): array => [$grant->reference, $grant->income->cents, $grant->earned->cents], $accounts->grants));
        $this->assertBalance($accounts, socialFund: 0, earlier: 0, surplus: 0);
    }

    /**
     * 100 € paid for a joint order before the others give theirs: they are owed to the association
     */
    public function test_what_was_paid_for_others_in_advance_is_owed_by_them(): void
    {
        $bank = $this->anAccount();
        $first = $this->firstYear(opening: $this->opening([$bank->id => 50_000]));
        $order = $this->anEquityCategory('Pedido conjunto', EquityKind::ThirdParty)->id;
        $this->anEntry(EntryKind::Equity, 10_000, categoryId: $order, movement: EquityMovement::ThirdPartyHandedOver);
        $accounts = $this->shown($first);

        $this->assertSame([['treasury', 'Banco', 40_000, null], ['third_party_advances', 'Pedido conjunto', 10_000, null]], $this->items($accounts));
        $this->assertSame([50_000, 0], [$accounts->balance->assets()->cents, $accounts->balance->debts()->cents]);
        $this->assertBalance($accounts, socialFund: 50_000, earlier: 0, surplus: 0);
    }

    /**
     * 6.000 € of a grant come in the year after it was spent, with 1.000 € of fees: next to nothing of
     * the income of the year, and most of what came in
     */
    public function test_public_funding_is_looked_at_as_it_came_in_and_as_it_counts(): void
    {
        [$first] = $this->anEmptyBank();
        $grant = $this->grantOf(600_000, '2026/14');
        $this->isSpentOn($grant, 600_000, '2026-04-01');
        $this->anEntry(EntryKind::Income, 100_000);
        $funding = $this->shown($first)->publicFunding;
        $this->assertSame([0, 100_000, 600_000, 700_000], [$funding->received->cents, $funding->collected->cents, $funding->imputed->cents, $funding->income->cents]);
        $this->assertTrue($funding->mayApply());

        $second = $this->theFollowing($first);
        $this->comesIn($grant, 600_000, '2027-03-01');
        $this->anEntry(EntryKind::Income, 100_000, '2027-04-01');
        $funding = $this->shown($second)->publicFunding;
        $this->assertSame([600_000, 700_000, 0, 100_000], [$funding->received->cents, $funding->collected->cents, $funding->imputed->cents, $funding->income->cents]);
        $this->assertTrue($funding->mayApply());
    }

    /**
     * @return array{FiscalYear, Account}
     */
    private function anEmptyBank(): array
    {
        $bank = $this->anAccount();

        return [$this->firstYear(opening: $this->opening([$bank->id => 0])), $bank];
    }

    private function theFollowing(FiscalYear $year): FiscalYear
    {
        $this->approved($year);
        $following = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo($following->startsOn->format('Y').'-06-01 10:00:00');

        return $following;
    }

    private function comesIn(Grant $grant, int $cents, string $on): void
    {
        $this->anEntry(EntryKind::Income, $cents, $on, categoryId: $this->usual('Subvenciones de la actividad'), activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Received, $cents)]);
    }

    private function isSpentOn(Grant $grant, int $cents, string $on): void
    {
        $this->anEntry(EntryKind::Expense, $cents, $on, categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, $cents)]);
    }

    private function isGivenBack(Grant $grant, int $cents, string $on): void
    {
        $this->anEntry(EntryKind::Expense, $cents, $on, categoryId: $this->usual('Reintegro de subvenciones'), activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Repaid, $cents)]);
    }

    /**
     * 2026: 3.200 € in the bank, a deposit of 600 €, a loan of 1.000 €, 150 € to collect and 250 € to pay
     *
     * @return array{FiscalYear, Account, Grant, Grant}
     */
    private function exampleYear(): array
    {
        $bank = $this->anAccount();
        $first = $this->firstYear(opening: $this->opening(
            [$bank->id => 320_000],
            [$this->equity(EquityKind::Deposit, 'Fianza', 60_000), $this->equity(EquityKind::Loan, 'Préstamo', 100_000)],
            [$this->pending(PendingDirection::Receivable, 'Rifa', 15_000), $this->pending(PendingDirection::Payable, 'Imprenta', 25_000)],
        ));
        $opening = TreasuryPendingModel::query()->pluck('id', 'concept');
        // One paid in advance and spent in part, and one spent and still to come
        $received = $this->grantOf(200_000, '2026/14');
        $spent = $this->grantOf(60_000, '2026/20');
        $this->anEntry(EntryKind::Income, 240_000);
        $this->anEntry(EntryKind::Income, 14_000, categoryId: $this->usual('Otros ingresos'), settles: $opening['Rifa'], whole: true);
        $this->anEntry(EntryKind::Expense, 25_000, categoryId: $this->usual('Publicidad e imprenta'), settles: $opening['Imprenta']);
        $this->anEntry(EntryKind::Income, 200_000, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($received, GrantShareKind::Received, 200_000)]);
        $this->anEntry(EntryKind::Expense, 150_000, categoryId: $this->usual('Material y juegos'), grants: [$this->share($received, GrantShareKind::Spent, 150_000)]);
        $this->anEntry(EntryKind::Expense, 60_000, categoryId: $this->usual('Material y juegos'), grants: [$this->share($spent, GrantShareKind::Spent, 60_000)]);
        $this->anEntry(EntryKind::Expense, 180_000);
        $this->anEntry(EntryKind::Equity, 40_000, categoryId: $this->usual('Préstamo'), movement: EquityMovement::LoanRepaid);
        $this->aPending($first, PendingDirection::Receivable, 12_000, 'Cuotas de diciembre');
        $this->aPending($first);

        return [$first, $bank, $received, $spent];
    }

    private function grantOf(int $cents, string $reference): Grant
    {
        $grant = $this->aGrant(reference: $reference);

        return $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['reference' => $reference, 'granted' => Money::fromCents($cents), 'grantedOn' => new DateTimeImmutable('2026-02-01')]));
    }

    private function shown(FiscalYear $year): AnnualAccounts
    {
        return app(ClosingServiceInterface::class)->show($year->id)->accounts;
    }

    private function activityOf(AnnualAccounts $accounts): ActivityOutcome
    {
        $this->assertCount(1, $accounts->activities);

        return $accounts->activities[0];
    }

    private function assertBalance(AnnualAccounts $accounts, int $socialFund, int $earlier, int $surplus): void
    {
        $this->assertSame([$socialFund, $earlier, $surplus, 0], [$accounts->balance->socialFund->cents, $accounts->balance->earlierSurplus->cents, $accounts->balance->surplus->cents, $accounts->balance->gap()->cents]);
        $this->assertSame($surplus, $accounts->result->total(CategoryType::Income)->minus($accounts->result->total(CategoryType::Expense))->cents);
    }

    /**
     * @return list<array{string, int, int}>
     */
    private function results(AnnualAccounts $accounts): array
    {
        return array_map(static fn (CategoryResult $category): array => [$category->name, $category->book->cents, $category->adjustments->cents], $accounts->result->categories);
    }

    /**
     * @return list<array{string, string, int, string|null}>
     */
    private function items(AnnualAccounts $accounts): array
    {
        return array_map(static fn (BalanceItem $item): array => [$item->section->value, $item->name, $item->amount->cents, $item->detail], $accounts->balance->items);
    }

    /**
     * @param  list<PlannedCategory>  $categories
     * @return list<array{string, int|null, int, int}>
     */
    private function planned(array $categories): array
    {
        return array_map(static fn (PlannedCategory $category): array => [$category->name, $category->planned?->cents, $category->inYear->cents, $category->actual->cents], $categories);
    }
}
