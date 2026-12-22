<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

final class OpeningServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_the_first_year_opens_with_all_the_association_had_and_owed(): void
    {
        $actor = UserModel::factory()->create();
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);

        $year = $this->openings()->openFirstYear('2026-01-01', $this->opening(
            [$bank->id => 150_000, $cash->id => 0],
            [$this->equity(EquityKind::Loan, 'Préstamo de la federación', 50_000), $this->equity(EquityKind::Deposit, 'Fianza del local', 30_000)],
            [$this->pending(PendingDirection::Receivable, 'Patrocinio', 7_000), $this->pending(PendingDirection::Payable, 'Luz', 2_500)],
        ), $actor->id);

        $this->assertDatabaseHas('treasury_fiscal_years', [
            'id' => $year->id, 'position' => 1, 'label' => '2026', 'status' => 'open', 'unapproved' => null, 'opened_by' => $actor->id,
        ]);
        $opening = $this->current();
        $this->assertSame(150_000, $opening->balanceOf($bank->id)->cents);
        $this->assertSame(0, $opening->balanceOf($cash->id)->cents);
        $this->assertSame(['Préstamo de la federación', 'Fianza del local'], array_map(static fn ($position): string => $position->name->value, $opening->equity));
        $this->assertSame(['Patrocinio', 'Luz'], array_map(static fn ($pending): string => $pending->concept, $opening->pendings));
        $this->assertSame(134_500, $opening->socialFund()->cents);
        $this->assertDatabaseHas('treasury_categories', ['name' => 'Fianza del local', 'type' => 'equity', 'equity_kind' => 'deposit']);
        $this->assertDatabaseHas('treasury_pendings', ['concept' => 'Luz', 'origin' => 'opening', 'direction' => 'payable', 'amount_cents' => 2_500]);
        // An account that held nothing has no row: it was never used
        $this->assertDatabaseCount('treasury_opening_balances', 1);
    }

    public function test_the_first_year_starts_on_the_month_of_the_settings(): void
    {
        $bank = $this->anAccount();
        $this->saveSettings(new TreasurySettings(StartMonth::of(9), [], null));

        $this->assertSame('2025-09-01', $this->openings()->yearUnderWay()->format('Y-m-d'));
        $choices = array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), $this->openings()->startChoices());
        $this->assertSame(['2020-09-01', '2026-09-01'], [$choices[0], $choices[count($choices) - 1]]);

        foreach (['2026-01-01', '2019-09-01', '2027-09-01', '2026-09-02', 'mañana', ''] as $startsOn) {
            $this->assertYearRefused(FiscalYearRefusal::StartNotOffered, fn () => $this->openings()->openFirstYear($startsOn, $this->opening([$bank->id => 0]), null));
        }

        $this->assertSame('2025-2026', $this->openings()->openFirstYear('2025-09-01', $this->opening([$bank->id => 0]), null)->label);
    }

    public function test_it_is_opened_once(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening([$bank->id => 1]));

        $this->assertSame([], $this->openings()->startChoices());
        $this->assertYearRefused(FiscalYearRefusal::AlreadyStarted, fn () => $this->openings()->openFirstYear('2026-01-01', $this->opening([$bank->id => 2]), null));
        $this->assertSame(1, $this->current()->balanceOf($bank->id)->cents);
    }

    public function test_every_active_account_says_what_it_held(): void
    {
        $this->assertOpeningRefused(OpeningRefusal::NoAccounts, $this->opening([]));

        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);
        $off = $this->anAccount('Antigua', isActive: false);

        $this->assertOpeningRefused(OpeningRefusal::BalanceMissing, $this->opening([$bank->id => 100]));
        $this->assertOpeningRefused(OpeningRefusal::AccountUnknown, $this->opening([$bank->id => 100, $cash->id => 0, $off->id => 0]));
        $this->assertOpeningRefused(OpeningRefusal::AccountUnknown, $this->opening([$bank->id => 100, $cash->id => 0, '019b0000-0000-7000-8000-000000000000' => 0]));
        $twice = new Opening([...$this->opening([$bank->id => 1, $cash->id => 0])->balances, ...$this->opening([$bank->id => 2])->balances], [], []);
        $this->assertOpeningRefused(OpeningRefusal::AccountUnknown, $twice);
        $this->assertDatabaseCount('treasury_fiscal_years', 0);
    }

    public function test_only_a_bank_opens_overdrawn(): void
    {
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);

        $this->assertOpeningRefused(OpeningRefusal::CashOverdrawn, $this->opening([$bank->id => 0, $cash->id => -1]));
        $this->openings()->openFirstYear('2026-01-01', $this->opening([$bank->id => -500, $cash->id => 100]), null);

        $this->assertSame(-400, $this->current()->socialFund()->cents);
    }

    public function test_two_things_never_share_a_name(): void
    {
        $bank = $this->anAccount();

        $this->assertOpeningRefused(OpeningRefusal::NameTaken, $this->opening([$bank->id => 0], [
            $this->equity(EquityKind::Loan, 'Local', 1), $this->equity(EquityKind::Deposit, 'LOCAL', 1),
        ]));

        // Another kind of thing, or income and expense
        $this->anEquityCategory('Fianza', EquityKind::Deposit);
        $this->assertOpeningRefused(OpeningRefusal::NameTaken, $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'fianza', 1)]));
        $this->assertOpeningRefused(OpeningRefusal::NameTaken, $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'donaciones', 1)]));
    }

    public function test_the_opening_is_corrected_keeping_what_is_the_same(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening(
            [$bank->id => 100],
            [$this->equity(EquityKind::Loan, 'Uno', 10), $this->equity(EquityKind::Loan, 'Dos', 20), $this->equity(EquityKind::Loan, 'Tres', 30)],
            [$this->pending(PendingDirection::Payable, 'Luz', 5), $this->pending(PendingDirection::Payable, 'Agua', 6)],
        ));
        $before = $this->current();
        [$one, $two] = [$before->equity[0]->categoryId, $before->equity[1]->categoryId];
        $light = $before->pendings[0]->id;

        // Names swapped, one gone, one new, and a pending changed
        $this->correct($this->opening(
            [$bank->id => 200],
            [$this->equity(EquityKind::Loan, 'Dos', 11, $one), $this->equity(EquityKind::ThirdParty, 'Uno', 20, $two), $this->equity(EquityKind::Deposit, 'Cuatro', 40)],
            [$this->pending(PendingDirection::Receivable, 'Luz devuelta', 7, $light)],
        ));

        $after = $this->current();
        $this->assertSame(200, $after->balanceOf($bank->id)->cents);
        $this->assertSame([$one, $two], [$after->equity[0]->categoryId, $after->equity[1]->categoryId]);
        $this->assertSame(['Dos', 'Uno', 'Cuatro'], array_map(static fn ($position): string => $position->name->value, $after->equity));
        $this->assertSame([11, 20, 40], array_map(static fn ($position): int => $position->amount->cents, $after->equity));
        $this->assertSame(EquityKind::ThirdParty, $after->equity[1]->kind);
        $this->assertCount(1, $after->pendings);
        $this->assertSame($light, $after->pendings[0]->id);
        $this->assertSame(PendingDirection::Receivable, $after->pendings[0]->direction);
        // What went is of the opening no more, and its category stays in the catalogue
        $this->assertDatabaseHas('treasury_categories', ['name' => 'Tres', 'equity_kind' => 'loan']);
        $this->assertDatabaseCount('treasury_opening_equity', 3);
        $this->assertSame(1, TreasuryPendingModel::query()->count());
    }

    public function test_a_loan_already_in_the_catalogue_is_taken_over(): void
    {
        $bank = $this->anAccount();
        $loan = $this->anEquityCategory('Préstamo');
        $other = $this->anEquityCategory('Otro');

        $this->firstYear(opening: $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'PRÉSTAMO', 10)]));

        $this->assertSame($loan->id, $this->current()->equity[0]->categoryId);
        $this->assertSame('PRÉSTAMO', $this->current()->equity[0]->name->value);
        // One of the opening keeps its own category: it cannot be called as another
        $this->assertChangeRefused(OpeningRefusal::NameTaken, $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Otro', 10, $loan->id)]));
        $this->assertDatabaseHas('treasury_categories', ['id' => $other->id, 'name' => 'Otro']);
    }

    public function test_a_loan_taken_over_and_taken_out_stays_in_the_catalogue(): void
    {
        $bank = $this->anAccount();
        $loan = $this->anEquityCategory('Préstamo');
        $year = $this->firstYear(opening: $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 10)]));

        $this->correct($this->opening([$bank->id => 0]));
        $this->assertDatabaseHas('treasury_categories', ['id' => $loan->id, 'name' => 'Préstamo']);
        $this->assertSame([], $this->current()->equity);

        // Its name is still its own: nothing of another kind takes it, not even in the same change
        $this->correct($this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 20)]));
        $this->assertChangeRefused(OpeningRefusal::NameTaken, $this->opening([$bank->id => 0], [$this->equity(EquityKind::Deposit, 'Préstamo', 20)]));

        app(FiscalYearServiceInterface::class)->delete($year->id, null);
        $this->assertDatabaseHas('treasury_categories', ['id' => $loan->id]);
        app(CategoryServiceInterface::class)->delete($loan->id);
        $this->assertDatabaseMissing('treasury_categories', ['id' => $loan->id]);
    }

    public function test_one_switched_off_is_not_taken_over(): void
    {
        $bank = $this->anAccount();
        $loan = $this->anEquityCategory('Préstamo');
        $this->editCategory($loan->id, new CategoryDataDTO('Préstamo', CategoryType::Equity, equityKind: EquityKind::Loan, isActive: false));

        $this->assertOpeningRefused(OpeningRefusal::CategoryInactive, $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'préstamo', 10)]));

        // One it already has may be switched off later, and is still corrected
        $this->editCategory($loan->id, new CategoryDataDTO('Préstamo', CategoryType::Equity, equityKind: EquityKind::Loan));
        $this->firstYear(opening: $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 10)]));
        $this->editCategory($loan->id, new CategoryDataDTO('Préstamo', CategoryType::Equity, equityKind: EquityKind::Loan, isActive: false));
        $this->correct($this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 30, $loan->id)]));
        $this->assertSame(30, $this->current()->equity[0]->amount->cents);
    }

    public function test_who_opened_it_and_corrected_it_and_what_is_kept(): void
    {
        [$ana, $leo] = UserModel::factory()->count(2)->create()->all();
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);
        $year = $this->openings()->openFirstYear('2026-01-01', $this->opening(
            [$bank->id => 100, $cash->id => 0],
            [$this->equity(EquityKind::Loan, 'Préstamo', 10), $this->equity(EquityKind::Deposit, 'Fianza', 20)],
            [$this->pending(PendingDirection::Payable, 'Luz', 5)],
        ), $ana->id);
        $opening = $this->current();

        $this->openings()->change($this->opening(
            [$bank->id => 250, $cash->id => 0],
            [$this->equity(EquityKind::Loan, 'Préstamo largo', 10, $opening->equity[0]->categoryId)],
            [$this->pending(PendingDirection::Payable, 'Luz', 7, $opening->pendings[0]->id), $this->pending(PendingDirection::Receivable, 'Rifa', 9)],
        ), $opening->fingerprint(), $leo->id);

        $this->assertSame([
            ['created', $ana->id, []],
            ['updated', $leo->id, [
                'balance Banco: 100 → 250',
                'equity_name Préstamo: Préstamo → Préstamo largo',
                'equity_name Fianza: Fianza → -',
                'equity_kind Fianza: deposit → -',
                'equity_amount Fianza: 20 → -',
                'pending_amount Luz: 5 → 7',
                'pending_concept Rifa: - → Rifa',
                'pending_direction Rifa: - → receivable',
                'pending_amount Rifa: - → 9',
            ]],
        ], $this->history(ChangeSubject::Opening, $year->id));
    }

    public function test_saving_it_as_it_was_leaves_no_trace(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 100]));

        $this->correct($this->opening([$bank->id => 100]));

        $this->assertCount(1, $this->history(ChangeSubject::Opening, $year->id));
    }

    public function test_an_id_that_is_not_of_this_opening_never_touches_the_record_it_names(): void
    {
        $bank = $this->anAccount();
        $other = TreasuryCategoryModel::query()->create(['name' => 'Ajena', 'type' => 'equity', 'equity_kind' => 'loan']);

        $this->firstYear(opening: $this->opening([$bank->id => 0], [$this->equity(EquityKind::Deposit, 'Propia', 10, $other->id)]));

        $this->assertSame('Ajena', $other->refresh()->name);
        $this->assertNotSame($other->id, $this->current()->equity[0]->categoryId);
    }

    public function test_the_same_id_given_twice_makes_two_records(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Uno', 1)], [$this->pending(PendingDirection::Payable, 'Luz', 1)]));
        $opening = $this->current();
        [$category, $pending] = [$opening->equity[0]->categoryId, $opening->pendings[0]->id];

        $this->correct($this->opening(
            [$bank->id => 0],
            [$this->equity(EquityKind::Loan, 'Uno', 1, $category), $this->equity(EquityKind::Loan, 'Dos', 2, $category)],
            [$this->pending(PendingDirection::Payable, 'Luz', 1, $pending), $this->pending(PendingDirection::Payable, 'Agua', 2, $pending)],
        ));

        $this->assertCount(2, $this->current()->equity);
        $this->assertCount(2, $this->current()->pendings);
    }

    public function test_an_account_switched_off_with_money_still_counts(): void
    {
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);
        $this->firstYear(opening: $this->opening([$bank->id => 100, $cash->id => 50]));
        $this->editAccount($cash->id, new AccountDataDTO('Caja', AccountType::Cash, isActive: false));

        $this->assertSame([$bank->id, $cash->id], array_map(static fn (Account $account): string => $account->id, $this->openings()->accounts()));
        $this->assertChangeRefused(OpeningRefusal::BalanceMissing, $this->opening([$bank->id => 100]));
        $this->correct($this->opening([$bank->id => 100, $cash->id => 60]));
        $this->assertSame(160, $this->current()->socialFund()->cents);
    }

    public function test_it_changes_only_while_the_first_year_is_open(): void
    {
        $bank = $this->anAccount();
        $this->assertYearRefused(FiscalYearRefusal::NotStarted, fn () => $this->correct($this->opening([$bank->id => 1])));
        $this->assertNull($this->openings()->current());

        $this->closed($this->firstYear(opening: $this->opening([$bank->id => 1])));

        $this->assertYearRefused(FiscalYearRefusal::NotOpen, fn () => $this->correct($this->opening([$bank->id => 2])));
        $this->assertSame(1, $this->current()->balanceOf($bank->id)->cents);
    }

    public function test_a_correction_that_read_an_older_opening_undoes_nothing(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening([$bank->id => 100]));
        $read = $this->current()->fingerprint();
        $this->correct($this->opening([$bank->id => 200], [$this->equity(EquityKind::Loan, 'Préstamo', 50)]));

        $this->assertRefusedBecause(OpeningRefusal::ChangedMeanwhile, fn () => $this->openings()->change($this->opening([$bank->id => 300]), $read, null));

        $this->assertSame(200, $this->current()->balanceOf($bank->id)->cents);
        $this->assertCount(1, $this->current()->equity);
    }

    public function test_the_year_under_way_is_the_display_zone_s(): void
    {
        $this->useUtcStorage();
        // 23:30 UTC on New Year's Eve is already 2027 in Madrid
        $this->travelTo('2026-12-31 23:30:00');

        $this->assertSame('2027-01-01', $this->openings()->yearUnderWay()->format('Y-m-d'));
        $choices = $this->openings()->startChoices();
        $this->assertSame('2028-01-01', $choices[count($choices) - 1]->format('Y-m-d'));
    }

    private function openings(): OpeningServiceInterface
    {
        return app(OpeningServiceInterface::class);
    }

    private function current(): Opening
    {
        $opening = $this->openings()->current();
        $this->assertInstanceOf(Opening::class, $opening);

        return $opening;
    }

    private function assertOpeningRefused(OpeningRefusal $reason, Opening $opening): void
    {
        $this->assertRefusedBecause($reason, fn () => $this->openings()->openFirstYear('2026-01-01', $opening, null));
    }

    private function assertChangeRefused(OpeningRefusal $reason, Opening $opening): void
    {
        $this->assertRefusedBecause($reason, fn () => $this->correct($opening));
    }

    private function assertRefusedBecause(OpeningRefusal $reason, callable $write): void
    {
        try {
            $write();
            $this->fail('It should be refused');
        } catch (OpeningRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }

    private function assertYearRefused(FiscalYearRefusal $reason, callable $write): void
    {
        try {
            $write();
            $this->fail('It should be refused');
        } catch (FiscalYearRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
