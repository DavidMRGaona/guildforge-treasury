<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\BalanceCheckStandingsInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

/**
 * How the checks stand against the ledger as it is now, whatever it said when they were made
 */
final class BalanceCheckStandingsTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->bank = $this->anAccount();
        $this->cash = $this->anAccount('Caja', AccountType::Cash);
        $this->firstYear('2026-01-01', $this->opening([$this->bank->id => 10_000, $this->cash->id => 500]));
    }

    public function test_the_balance_of_an_account_on_many_days_is_that_of_each_one(): void
    {
        $this->anEntry(cents: 1_000, on: '2026-02-01');
        $this->anEntry(cents: 50, on: '2026-02-01');
        $this->anEntry(EntryKind::Transfer, 2_000, '2026-02-03', toAccountId: $this->cash->id);
        $days = array_map(static fn (string $day): DateTimeImmutable => new DateTimeImmutable($day), ['2026-02-03', '2026-01-31', '2026-02-01', '2026-05-01', '2026-02-01']);

        foreach ([$this->bank, $this->cash] as $account) {
            $balances = app(TreasuryBalancesInterface::class);
            $on = $balances->onDays([$this->bank->id => $days, $this->cash->id => $days])[$account->id];

            $this->assertCount(4, $on);
            foreach ($days as $day) {
                $this->assertSame($balances->accounts($day)[$account->id]->cents, $on[$day->format('Y-m-d')]->cents);
            }
        }

        $this->assertSame([], app(TreasuryBalancesInterface::class)->onDays([]));
    }

    public function test_one_that_was_off_squares_once_the_missing_entry_is_there(): void
    {
        $check = $this->aCheck($this->bank, 9_000, '2026-03-01');
        $this->assertSame([-1_000, true], $this->standing($this->bank, $check->id));
        $this->assertSame([null, '2026-03-01', -1_000], $this->summary($this->bank));

        $this->anEntry(cents: 1_000, on: '2026-02-20');

        $this->assertSame([0, true], $this->standing($this->bank, $check->id));
        $this->assertSame(['2026-03-01', null, null], $this->summary($this->bank));
    }

    public function test_one_that_squared_does_not_any_more_once_an_older_entry_changes(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-02-20');
        $this->aCheck($this->bank, 10_000, '2026-02-01');
        $check = $this->aCheck($this->bank, 9_000, '2026-03-01');
        $this->assertSame(['2026-03-01', null, null], $this->summary($this->bank));

        app(EntryServiceInterface::class)->delete($entry->id, null);

        $this->assertSame([-1_000, true], $this->standing($this->bank, $check->id));
        $this->assertSame(['2026-02-01', '2026-03-01', -1_000], $this->summary($this->bank));
        // What comes after the day changes nothing
        $this->anEntry(cents: 400, on: '2026-03-02');
        $this->assertSame([-1_000, true], $this->standing($this->bank, $check->id));
    }

    public function test_only_the_last_one_made_of_a_day_counts(): void
    {
        $first = $this->aCheck($this->bank, 10_000, '2026-03-01');
        $second = $this->aCheck($this->bank, 9_990, '2026-03-01');
        // Made later, of a day before
        $this->aCheck($this->bank, 10_000, '2026-02-01');

        $this->assertSame([[0, false], [-10, true]], [$this->standing($this->bank, $first->id), $this->standing($this->bank, $second->id)]);
        $this->assertSame(['2026-02-01', '2026-03-01', -10], $this->summary($this->bank));
    }

    public function test_an_account_nobody_has_checked_has_nothing_to_tell(): void
    {
        $this->aCheck($this->cash, 500);

        $this->assertArrayNotHasKey($this->bank->id, $this->standings()->summaries());
        $this->assertNull($this->standings()->summaryOf($this->bank->id));
        $this->assertSame([], $this->standings()->ofAccount($this->bank->id));
    }

    public function test_the_accounts_that_no_check_squares_with_on_a_day(): void
    {
        $day = '2026-05-31';
        $unclassified = $this->anAccount('Pendiente de clasificar');
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $unclassified->id));
        $emptied = $this->anAccount('Banco antiguo');
        $this->editAccount($emptied->id, new AccountDataDTO('Banco antiguo', AccountType::Bank, isActive: false));
        $this->assertSame(['Banco', 'Caja'], $this->unchecked($day));

        // Of the day before, and with a difference: neither will do
        $this->aCheck($this->bank, 10_000, '2026-05-30');
        $this->aCheck($this->cash, 499, $day);
        $this->assertSame(['Banco', 'Caja'], $this->unchecked($day));

        $this->aCheck($this->bank, 10_000, $day);
        $this->aCheck($this->cash, 500, $day);
        $this->assertSame([], $this->unchecked($day));

        // Switched off with money in it that day, it has to be checked too
        $this->editAccount($emptied->id, new AccountDataDTO('Banco antiguo', AccountType::Bank));
        $this->anEntry(EntryKind::Transfer, 100, '2026-05-01', $this->bank->id, $emptied->id);
        $this->editAccount($emptied->id, new AccountDataDTO('Banco antiguo', AccountType::Bank, isActive: false));
        $this->assertSame(['Banco', 'Banco antiguo'], $this->unchecked($day));
    }

    public function test_the_last_one_made_of_the_day_is_the_one_that_has_to_square(): void
    {
        $this->aCheck($this->cash, 500, '2026-05-31');
        $this->aCheck($this->bank, 10_000, '2026-05-31');
        $this->assertSame([], $this->unchecked('2026-05-31'));

        $this->aCheck($this->bank, 9_000, '2026-05-31');
        $this->assertSame(['Banco'], $this->unchecked('2026-05-31'));

        $this->aCheck($this->bank, 10_000, '2026-05-31');
        $this->assertSame([], $this->unchecked('2026-05-31'));
    }

    public function test_an_account_there_was_not_that_day_yet_is_not_missed(): void
    {
        config()->set('app.display_timezone', 'Europe/Madrid');
        // Already the 1st of June in Madrid
        $this->travelTo(new DateTimeImmutable('2026-05-31 22:30:00 UTC'));
        $new = $this->anAccount('Nueva');
        $this->assertSame(['Banco', 'Caja', 'Nueva'], $this->unchecked('2026-06-01'));
        $this->assertSame(['Banco', 'Caja'], $this->unchecked('2026-05-31'));

        // What is entered of the days before makes it one of them, whatever it adds up to
        $this->anEntry(EntryKind::Transfer, 100, '2026-05-31', $this->bank->id, $new->id);
        $this->anEntry(EntryKind::Transfer, 100, '2026-05-31', $new->id, $this->bank->id);
        $this->assertSame(['Banco', 'Caja', 'Nueva'], $this->unchecked('2026-05-31'));
        $this->assertSame(['Banco', 'Caja'], $this->unchecked('2026-05-30'));

        // And so does opening with money in it
        $opened = $this->anAccount('Abierta');
        $this->correct($this->opening([$this->bank->id => 10_000, $this->cash->id => 500, $new->id => 0, $opened->id => 1]));
        $this->assertSame(['Banco', 'Caja', 'Abierta'], $this->unchecked('2026-05-30'));
    }

    public function test_it_tells_the_truth_whatever_changes_in_the_ledger(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-02-20');
        $check = $this->aCheck($this->bank, 9_000, '2026-03-01');
        $difference = fn (): int => $this->standing($this->bank, $check->id)[0];
        $this->assertSame(0, $difference());

        // Another amount
        $this->editEntry($entry->id, $this->entryData(cents: 1_500, on: '2026-02-20'));
        $this->assertSame(500, $difference());

        // Another day, after the one checked and back
        $this->editEntry($entry->id, $this->entryData(cents: 1_500, on: '2026-03-02'));
        $this->assertSame(-1_000, $difference());
        $this->editEntry($entry->id, $this->entryData(cents: 1_000, on: '2026-03-01'));
        $this->assertSame(0, $difference());

        // The opening corrected
        $this->correct($this->opening([$this->bank->id => 10_200, $this->cash->id => 500]));
        $this->assertSame(-200, $difference());
    }

    public function test_it_tells_the_truth_after_a_reversal(): void
    {
        app(FiscalYearServiceInterface::class)->delete(app(FiscalYearRepositoryInterface::class)->first()->id ?? '', null);
        $year = $this->firstYear('2025-01-01', $this->opening([$this->bank->id => 10_000, $this->cash->id => 500]));
        app(FiscalYearServiceInterface::class)->openNext(null);
        $entry = $this->anEntry(cents: 1_000, on: '2025-02-01');
        $approved = $this->aCheck($this->bank, 9_000, '2025-12-31');
        $before = $this->aCheck($this->bank, 9_000, '2026-01-31');
        $after = $this->aCheck($this->bank, 9_400, '2026-03-01');
        $this->approved($year);

        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-02-01'), Money::fromCents(400), 'Contraasiento', 'De más'));

        $this->assertSame([0, 0, 0], array_map(fn (BalanceCheck $check): int => $this->standing($this->bank, $check->id)[0], [$approved, $before, $after]));
        $this->assertSame(['2026-03-01', null, null], $this->summary($this->bank));
    }

    /**
     * @return array{int, bool} the difference now, and whether it counts
     */
    private function standing(Account $account, string $checkId): array
    {
        $standing = $this->standings()->ofAccount($account->id)[$checkId];

        return [$standing->difference->cents, $standing->counts];
    }

    /**
     * @return array{string|null, string|null, int|null}
     */
    private function summary(Account $account): array
    {
        $summary = $this->standings()->summaries()[$account->id];
        $this->assertEquals($summary, $this->standings()->summaryOf($account->id));

        return [$summary->squaredOn?->format('Y-m-d'), $summary->offOn?->format('Y-m-d'), $summary->offBy?->cents];
    }

    /**
     * @return list<string>
     */
    private function unchecked(string $day): array
    {
        return array_map(static fn (Account $account): string => $account->name->value, $this->standings()->uncheckedOn(new DateTimeImmutable($day)));
    }

    private function standings(): BalanceCheckStandingsInterface
    {
        return app(BalanceCheckStandingsInterface::class);
    }
}
