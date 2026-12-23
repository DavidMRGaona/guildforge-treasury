<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\BalanceCheckDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\BalanceCheckRefusal;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\AccountRefusedException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

final class BalanceCheckServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private Account $cash;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->bank = $this->anAccount();
        $this->cash = $this->anAccount('Caja', AccountType::Cash);
        $this->year = $this->firstYear('2026-01-01', $this->opening([$this->bank->id => 10_000, $this->cash->id => 500]));
    }

    public function test_it_keeps_what_there_was_what_the_ledger_said_and_who_checked(): void
    {
        $actor = UserModel::factory()->create();
        $this->anEntry(cents: 1_000, on: '2026-03-01');
        // The day after is not counted
        $this->anEntry(cents: 300, on: '2026-03-02');

        $check = $this->aCheck($this->bank, 8_500, '2026-03-01', ' Falta un recibo ', $actor->id);

        $this->assertSame([9_000, -500], [$check->book->cents, $check->difference()->cents]);
        $this->assertDatabaseHas('treasury_balance_checks', [
            'id' => $check->id, 'account_id' => $this->bank->id, 'fiscal_year_id' => $this->year->id, 'real_cents' => 8_500, 'book_cents' => 9_000,
            'note' => 'Falta un recibo', 'checked_by' => $actor->id,
        ]);
    }

    public function test_checking_enters_nothing_in_the_ledger(): void
    {
        $this->aCheck($this->bank, 1);

        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_the_day_is_from_the_first_year_until_today_where_people_are(): void
    {
        $this->assertDays('2026-01-01', '2026-06-15');
        $this->assertRefused(BalanceCheckRefusal::NoFiscalYear, fn () => $this->aCheck($this->bank, 0, '2025-12-31'));
        $this->assertRefused(BalanceCheckRefusal::FutureDate, fn () => $this->aCheck($this->bank, 0, '2026-06-16'));
        $this->aCheck($this->bank, 0, '2026-01-01');

        // Late on the 15th in UTC it is already the 16th in Madrid
        config()->set('app.display_timezone', 'Europe/Madrid');
        $this->travelTo(new DateTimeImmutable('2026-06-15 23:30:00 UTC'));
        $this->assertDays('2026-01-01', '2026-06-16');
        $this->aCheck($this->bank, 0, '2026-06-16');
        $this->assertDatabaseCount('treasury_balance_checks', 2);
    }

    public function test_without_the_year_of_today_the_last_day_is_that_of_the_last_year(): void
    {
        $this->travelTo('2027-02-01 10:00:00');

        $this->assertDays('2026-01-01', '2026-12-31');
        $this->assertRefused(BalanceCheckRefusal::NoFiscalYear, fn () => $this->aCheck($this->bank, 0, '2027-01-15'));
    }

    public function test_it_is_checked_whatever_the_state_of_the_year(): void
    {
        $this->closed($this->year);
        $this->aCheck($this->bank, 10_000);
        app(FiscalYearServiceInterface::class)->approve($this->year->id);
        $this->aCheck($this->bank, 10_000);

        $this->assertDatabaseCount('treasury_balance_checks', 2);
    }

    public function test_a_bank_may_be_overdrawn_and_a_cash_box_never(): void
    {
        $this->aCheck($this->bank, -100);
        $this->aCheck($this->cash, 0);

        $this->assertRefused(BalanceCheckRefusal::CashBelowZero, fn () => $this->aCheck($this->cash, -1));
    }

    public function test_an_account_switched_off_is_still_checked(): void
    {
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, isActive: false));

        $this->assertNull($this->checks()->refusal($this->cash->id));
        $this->assertSame(0, $this->aCheck($this->cash, 500)->difference()->cents);
    }

    public function test_the_account_of_what_is_not_classified_yet_is_not_checked(): void
    {
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $this->cash->id));

        $this->assertSame(BalanceCheckRefusal::NotARealAccount, $this->checks()->refusal($this->cash->id));
        $this->assertRefused(BalanceCheckRefusal::NotARealAccount, fn () => $this->aCheck($this->cash, 0));
        $this->assertNull($this->checks()->refusal($this->bank->id));
    }

    public function test_before_the_first_year_there_is_nothing_to_check(): void
    {
        app(FiscalYearServiceInterface::class)->delete($this->year->id, null);

        $this->assertSame(BalanceCheckRefusal::NoFiscalYear, $this->checks()->refusal($this->bank->id));
        $this->assertNull($this->checks()->days());
        $this->assertRefused(BalanceCheckRefusal::NoFiscalYear, fn () => $this->aCheck($this->bank, 0));
    }

    public function test_a_first_year_that_has_not_started_has_no_days_yet(): void
    {
        app(FiscalYearServiceInterface::class)->delete($this->year->id, null);
        $this->firstYear('2027-01-01', $this->opening([$this->bank->id => 0, $this->cash->id => 0]));

        $this->assertNull($this->checks()->days());
        $this->assertSame(BalanceCheckRefusal::NoFiscalYear, $this->checks()->refusal($this->bank->id));
    }

    public function test_it_is_not_saved_over_a_ledger_that_changed_meanwhile(): void
    {
        $seen = $this->checks()->book($this->bank->id, new DateTimeImmutable('2026-03-01'));
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(function (): void {
            $this->anEntry(cents: 700, on: '2026-02-01');
        }));

        $this->assertRefused(BalanceCheckRefusal::LedgerChanged, fn () => $this->checks()->check($this->data($this->bank, 10_000), $seen, null));
        $this->assertDatabaseCount('treasury_balance_checks', 0);
    }

    public function test_it_keeps_the_ledger_still_while_it_is_made_and_deleted(): void
    {
        $lock = new class extends TreasuryWriteLock
        {
            /** @var list<string> */
            public array $asked = [];

            public function acquire(): void
            {
                $this->asked[] = 'for itself';
                parent::acquire();
            }

            public function share(): void
            {
                $this->asked[] = 'shared';
                parent::share();
            }
        };
        $this->app->instance(TreasuryWriteLock::class, $lock);

        $check = $this->aCheck($this->bank, 0);
        $this->checks()->delete($check->id, null);

        // Shared, an entry could be written between reading the ledger and keeping what it said
        $this->assertSame(['for itself', 'for itself'], $lock->asked);
    }

    public function test_an_account_that_is_not_there_is_not_found(): void
    {
        $this->expectException(AccountNotFoundException::class);

        $this->checks()->check(new BalanceCheckDataDTO('019b0000-0000-7000-8000-000000000000', new DateTimeImmutable('2026-03-01'), Money::zero()), Money::zero(), null);
    }

    public function test_one_is_deleted_while_its_year_is_open_and_leaves_what_it_said(): void
    {
        $maker = UserModel::factory()->create();
        $actor = UserModel::factory()->create();
        $check = $this->aCheck($this->bank, 9_000, '2026-03-01', 'Mal contado', $maker->id);
        $this->travelTo('2026-06-20 10:00:00');

        $this->checks()->delete($check->id, $actor->id);

        $this->assertDatabaseCount('treasury_balance_checks', 0);
        // Under the account it was of
        $this->assertSame(
            [['deleted', $actor->id, [
                'account: Banco → -', 'checked_on: 2026-03-01 → -', 'real_balance: 9000 → -', 'book_balance: 10000 → -', 'check_note: Mal contado → -',
                'checked_by: '.$maker->id.' → -', 'checked_at: 2026-06-15T10:00:00+00:00 → -',
            ]]],
            $this->history(ChangeSubject::BalanceCheck, $this->bank->id),
        );
        $this->expectException(BalanceCheckNotFoundException::class);
        $this->checks()->delete($check->id, null);
    }

    public function test_one_of_a_year_closed_or_approved_stays(): void
    {
        $check = $this->aCheck($this->bank, 9_000);
        $this->closed($this->year);

        $this->assertSame(BalanceCheckRefusal::YearNotOpen, $this->checks()->deletionRefusal($check->id));
        $this->assertRefused(BalanceCheckRefusal::YearNotOpen, fn () => $this->checks()->delete($check->id, null));
        app(FiscalYearServiceInterface::class)->approve($this->year->id);
        $this->assertRefused(BalanceCheckRefusal::YearNotOpen, fn () => $this->checks()->delete($check->id, null));
        $this->assertDatabaseCount('treasury_balance_checks', 1);
    }

    public function test_an_account_and_a_year_with_checks_are_not_deleted(): void
    {
        $new = $this->anAccount('Nueva');
        $check = $this->aCheck($new, 0);
        $accounts = app(AccountServiceInterface::class);
        $years = app(FiscalYearServiceInterface::class);

        $this->assertSame(AccountRefusal::HasBalanceChecks, $accounts->deletionRefusal($new->id));
        $this->assertThrows(static fn () => $accounts->delete($new->id), static fn (Throwable $refused): bool => $refused instanceof AccountRefusedException && $refused->reason === AccountRefusal::HasBalanceChecks);
        $this->assertSame(FiscalYearRefusal::HasBalanceChecks, $years->deletionRefusal($this->year->id));
        $this->assertThrows(fn () => $years->delete($this->year->id, null), static fn (Throwable $refused): bool => $refused instanceof FiscalYearRefusedException && $refused->reason === FiscalYearRefusal::HasBalanceChecks);

        $this->checks()->delete($check->id, null);
        $years->delete($this->year->id, null);
        $accounts->delete($new->id);
        $this->assertDatabaseCount('treasury_fiscal_years', 0);
    }

    public function test_the_ledger_goes_on_being_written_after_a_check(): void
    {
        $check = $this->aCheck($this->bank, 10_000, '2026-03-01');
        $this->anEntry(EntryKind::Income, 700, '2026-02-01');

        // What was seen then stays as it was
        $this->assertDatabaseHas('treasury_balance_checks', ['id' => $check->id, 'book_cents' => 10_000]);
        $this->assertSame(10_700, $this->checks()->book($this->bank->id, new DateTimeImmutable('2026-03-01'))->cents);
    }

    private function assertDays(string $from, string $to): void
    {
        $days = $this->checks()->days();
        $this->assertSame([$from, $to], [$days?->from->format('Y-m-d'), $days?->to->format('Y-m-d')]);
    }

    private function data(Account $account, int $cents): BalanceCheckDataDTO
    {
        return new BalanceCheckDataDTO($account->id, new DateTimeImmutable('2026-03-01'), Money::fromCents($cents));
    }

    private function checks(): BalanceCheckServiceInterface
    {
        return app(BalanceCheckServiceInterface::class);
    }

    private function assertRefused(BalanceCheckRefusal $reason, Closure $change): void
    {
        $this->assertThrows($change, static fn (Throwable $refused): bool => $refused instanceof BalanceCheckRefusedException && $refused->reason === $reason);
    }
}
