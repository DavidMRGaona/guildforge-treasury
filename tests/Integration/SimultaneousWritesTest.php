<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Enums\SettingsRefusal;
use Modules\Treasury\Domain\Exceptions\AccountRefusedException;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;
use Modules\Treasury\Domain\Exceptions\CategoryRefusedException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\Exceptions\SettingsRefusedException;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Two people write at once: whoever comes second waits for the lock and checks every rule with
 * what the first one left, so it is refused rather than leaving something that breaks them. The
 * other write runs inside the refused one's transaction here, so it is undone with it: what each
 * test looks at is the refusal.
 */
final class SimultaneousWritesTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-06-15 10:00:00');
    }

    public function test_the_month_is_refused_when_the_first_year_was_opened_meanwhile(): void
    {
        $this->meanwhile(fn () => $this->firstYear('2027-01-01'));

        $refused = $this->refusal(SettingsRefusedException::class, fn () => $this->saveSettings(new TreasurySettings(StartMonth::of(9), [], null)));

        $this->assertSame(SettingsRefusal::StartMonthFixed, $refused->reason);
        $this->assertSame(1, app(TreasurySettingsInterface::class)->current()->startMonth->value);
    }

    public function test_the_first_year_is_refused_when_the_month_was_changed_meanwhile(): void
    {
        $bank = $this->anAccount();
        // Read before, as the page that offers the days does
        $this->assertCount(7, app(OpeningServiceInterface::class)->startChoices());
        $this->meanwhile(function (): void {
            $this->saveSettings(new TreasurySettings(StartMonth::of(9), [], null));
        });

        $refused = $this->refusal(FiscalYearRefusedException::class, fn () => $this->firstYear('2027-01-01', $this->opening([$bank->id => 0])));

        $this->assertSame(FiscalYearRefusal::StartNotOffered, $refused->reason);
        $this->assertDatabaseCount('treasury_fiscal_years', 0);
    }

    public function test_the_first_year_is_opened_once(): void
    {
        $bank = $this->anAccount();
        $this->meanwhile(fn () => $this->firstYear('2026-01-01', $this->opening([$bank->id => 0])));

        $refused = $this->refusal(FiscalYearRefusedException::class, fn () => $this->firstYear('2027-01-01', $this->opening([$bank->id => 0])));

        $this->assertSame(FiscalYearRefusal::AlreadyStarted, $refused->reason);
    }

    public function test_the_first_year_is_refused_when_an_account_was_added_meanwhile(): void
    {
        $bank = $this->anAccount();
        $this->meanwhile(fn () => $this->anAccount('Caja', AccountType::Cash));

        $refused = $this->refusal(OpeningRefusedException::class, fn () => $this->firstYear('2027-01-01', $this->opening([$bank->id => 0])));

        $this->assertSame(OpeningRefusal::BalanceMissing, $refused->reason);
    }

    public function test_the_next_year_is_opened_once(): void
    {
        $this->firstYear('2027-01-01');
        $this->meanwhile(static function (): void {
            app(FiscalYearServiceInterface::class)->openNext(null);
        });

        $refused = $this->refusal(FiscalYearRefusedException::class, static fn () => app(FiscalYearServiceInterface::class)->openNext(null));

        $this->assertSame(FiscalYearRefusal::LastNotUnderWay, $refused->reason);
    }

    public function test_a_second_year_is_never_closed_while_another_waits_for_the_assembly(): void
    {
        $first = $this->firstYear('2025-01-01');
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->meanwhile(fn () => $this->closed($first));

        $refused = $this->refusal(FiscalYearRefusedException::class, static fn () => app(FiscalYearServiceInterface::class)->close($second->id));

        $this->assertSame(FiscalYearRefusal::EarlierNotApproved, $refused->reason);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $second->id, 'status' => 'open']);
    }

    public function test_the_opening_is_kept_when_the_year_was_closed_meanwhile(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear('2026-01-01', $this->opening([$bank->id => 100]));
        $this->meanwhile(fn () => $this->closed($year));

        $refused = $this->refusal(FiscalYearRefusedException::class, fn () => $this->correct($this->opening([$bank->id => 200])));

        $this->assertSame(FiscalYearRefusal::NotOpen, $refused->reason);
        $this->assertSame(100, app(OpeningServiceInterface::class)->current()?->balanceOf($bank->id)->cents);
    }

    public function test_a_correction_made_while_another_waits_is_not_undone(): void
    {
        $bank = $this->anAccount();
        $this->firstYear('2026-01-01', $this->opening([$bank->id => 100]));
        $this->meanwhile(function () use ($bank): void {
            $this->correct($this->opening([$bank->id => 200]));
        });

        $refused = $this->refusal(OpeningRefusedException::class, fn () => $this->correct($this->opening([$bank->id => 300])));

        $this->assertSame(OpeningRefusal::ChangedMeanwhile, $refused->reason);
    }

    public function test_an_account_changed_while_another_change_waits_is_not_undone(): void
    {
        $bank = $this->anAccount();
        $this->meanwhile(fn () => $this->editAccount($bank->id, new AccountDataDTO('Banco', AccountType::Bank, 'ES9121000418450200051332')));

        $refused = $this->refusal(AccountRefusedException::class, fn () => $this->editAccount($bank->id, new AccountDataDTO('Otro', AccountType::Bank)));

        $this->assertSame(AccountRefusal::ChangedMeanwhile, $refused->reason);
    }

    public function test_a_category_changed_while_another_change_waits_is_not_undone(): void
    {
        $rent = $this->aCategory();
        $this->meanwhile(fn () => $this->editCategory($rent->id, new CategoryDataDTO('Alquiler', CategoryType::Expense, ModelLine::Supplies)));

        $refused = $this->refusal(CategoryRefusedException::class, fn () => $this->editCategory($rent->id, new CategoryDataDTO('Otra', CategoryType::Expense, ModelLine::OtherCosts)));

        $this->assertSame(CategoryRefusal::ChangedMeanwhile, $refused->reason);
    }

    public function test_a_loan_is_kept_when_the_opening_took_it_over_meanwhile(): void
    {
        $bank = $this->anAccount();
        $loan = $this->anEquityCategory('Préstamo');
        $this->meanwhile(fn () => $this->firstYear('2027-01-01', $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 10)])));

        $refused = $this->refusal(CategoryRefusedException::class, static fn () => app(CategoryServiceInterface::class)->delete($loan->id));

        $this->assertSame(CategoryRefusal::InOpening, $refused->reason);
    }

    public function test_an_account_is_kept_when_the_settings_took_it_meanwhile(): void
    {
        $bank = $this->anAccount();
        $save = function () use ($bank): void {
            $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['transfer' => $bank->id], null));
        };
        $this->meanwhile($save);
        $deletion = $this->refusal(AccountRefusedException::class, static fn () => app(AccountServiceInterface::class)->delete($bank->id));
        $this->meanwhile($save);
        $switch = $this->refusal(AccountRefusedException::class, fn () => $this->editAccount($bank->id, new AccountDataDTO('Banco', AccountType::Bank, isActive: false)));

        $this->assertSame([AccountRefusal::InSettings, AccountRefusal::InSettings], [$deletion->reason, $switch->reason]);
        $this->assertDatabaseHas('treasury_accounts', ['id' => $bank->id, 'is_active' => true]);
    }

    public function test_the_settings_are_refused_when_the_account_was_deleted_meanwhile(): void
    {
        $bank = $this->anAccount();
        $this->meanwhile(static function () use ($bank): void {
            app(AccountServiceInterface::class)->delete($bank->id);
        });

        $refused = $this->refusal(SettingsRefusedException::class, fn () => $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['cash' => $bank->id], null)));

        $this->assertSame(SettingsRefusal::AccountUnavailable, $refused->reason);
    }

    public function test_nothing_is_entered_changed_nor_deleted_when_the_year_was_closed_meanwhile(): void
    {
        $year = $this->firstYear('2026-01-01');
        $entry = $this->anEntry();
        $close = fn () => $this->closed($year);

        foreach ([
            fn () => $this->anEntry(),
            fn () => $this->editEntry($entry->id, $this->entryData(cents: 1)),
            static fn () => app(EntryServiceInterface::class)->delete($entry->id, null),
        ] as $write) {
            $this->meanwhile($close);
            $this->assertSame(EntryRefusal::YearClosed, $this->refusal(EntryRefusedException::class, $write)->reason);
        }

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 1_000]);
    }

    public function test_an_entry_changed_while_another_change_waits_is_not_undone(): void
    {
        $this->firstYear('2026-01-01');
        $entry = $this->anEntry();
        $this->meanwhile(fn () => $this->editEntry($entry->id, $this->entryData(cents: 2_000)));

        $refused = $this->refusal(EntryRefusedException::class, fn () => $this->editEntry($entry->id, $this->entryData(cents: 3_000)));

        $this->assertSame(EntryRefusal::ChangedMeanwhile, $refused->reason);
    }

    public function test_a_category_deleted_meanwhile_takes_no_entry(): void
    {
        $this->firstYear('2026-01-01');
        $rent = $this->aCategory('Sede');
        $this->meanwhile(static function () use ($rent): void {
            app(CategoryServiceInterface::class)->delete($rent->id);
        });

        $refused = $this->refusal(EntryRefusedException::class, fn () => $this->anEntry(categoryId: $rent->id));

        $this->assertSame(EntryRefusal::CategoryUnavailable, $refused->reason);
    }

    public function test_what_got_an_entry_meanwhile_is_not_deleted(): void
    {
        $year = $this->firstYear('2026-01-01');
        $rent = $this->aCategory('Sede');
        $enter = fn () => $this->anEntry(categoryId: $rent->id);

        $this->meanwhile($enter);
        $this->assertSame(CategoryRefusal::HasEntries, $this->refusal(CategoryRefusedException::class, static fn () => app(CategoryServiceInterface::class)->delete($rent->id))->reason);
        $this->meanwhile($enter);
        $this->assertSame(FiscalYearRefusal::HasEntries, $this->refusal(FiscalYearRefusedException::class, static fn () => app(FiscalYearServiceInterface::class)->delete($year->id, null))->reason);
    }

    public function test_an_activity_with_an_entry_meanwhile_is_not_deleted(): void
    {
        $this->firstYear('2026-01-01');
        $activity = $this->anActivity();
        $this->meanwhile(fn () => $this->anEntry(activityId: $activity->id));

        $refused = $this->refusal(ActivityRefusedException::class, static fn () => app(ActivityServiceInterface::class)->delete($activity->id, null));

        $this->assertSame(ActivityRefusal::HasEntries, $refused->reason);
    }

    public function test_an_activity_archived_or_deleted_meanwhile_takes_no_entry(): void
    {
        $this->firstYear('2026-01-01');
        $activity = $this->anActivity();
        $activities = app(ActivityServiceInterface::class);

        foreach ([static fn () => $activities->archive($activity->id, null), static fn () => $activities->delete($activity->id, null)] as $write) {
            $this->meanwhile($write);
            $this->assertSame(EntryRefusal::ActivityUnavailable, $this->refusal(EntryRefusedException::class, fn () => $this->anEntry(activityId: $activity->id))->reason);
        }
    }

    public function test_the_name_of_an_activity_is_refused_when_somebody_took_it_meanwhile(): void
    {
        $this->meanwhile(fn () => $this->anActivity());

        $this->assertSame(ActivityRefusal::NameTaken, $this->refusal(ActivityRefusedException::class, fn () => $this->anActivity())->reason);
    }

    public function test_archiving_an_activity_does_not_undo_what_was_changed_meanwhile(): void
    {
        $activity = $this->anActivity();
        $this->meanwhile(fn () => $this->editActivity($activity->id, new ActivityDataDTO('Jornadas de mayo')));

        app(ActivityServiceInterface::class)->archive($activity->id, null);

        $this->assertDatabaseHas('treasury_activities', ['id' => $activity->id, 'name' => 'Jornadas de mayo', 'is_archived' => true]);
    }

    /**
     * @param  Closure(): mixed  $write
     */
    private function meanwhile(Closure $write): void
    {
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(static function () use ($write): void {
            $write();
        }));
    }

    /**
     * @template T of \Throwable
     *
     * @param  class-string<T>  $exception
     * @param  Closure(): mixed  $write
     * @return T
     */
    private function refusal(string $exception, Closure $write): \Throwable
    {
        try {
            $write();
        } catch (\Throwable $refused) {
            $this->assertInstanceOf($exception, $refused);

            return $refused;
        }

        $this->fail('It should be refused');
    }
}
