<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\GrantFiguresDTO;
use Modules\Treasury\Application\DTOs\GrantMovementDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Services\TreasuryReceivedGrants;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * The grants already under way when the first fiscal year started: what came in of them and was
 * spent before, and what the opening had still to be collected
 */
final class GrantsBeforeTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->bank = $this->anAccount();
    }

    public function test_what_came_in_and_was_spent_before_counts_in_its_figures(): void
    {
        $this->opens();
        $grant = $this->under(new GrantBefore(Money::fromCents(70_000), Money::fromCents(20_000)));
        $this->assertSame([70_000, 30_000, 20_000, 50_000], $this->figures($grant));

        $this->anEntry(EntryKind::Income, 30_000, categoryId: $this->ofGrants(), grants: [$this->share($grant, GrantShareKind::Received, 30_000)]);
        $this->anEntry(cents: 60_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 60_000)]);

        $this->assertSame([100_000, 0, 80_000, 20_000], $this->figures($grant));
        $now = app(GrantFiguresInterface::class)->of($grant->id);
        $this->assertSame([70_000, 20_000], [$now->receivedBefore->cents, $now->spentBefore->cents]);
        // The money is once in the ledger, as it was
        $this->assertSame(2, TreasuryEntryModel::query()->count());
    }

    /** Partly, with several entries, with more than there was, and undone since */
    public function test_what_settles_what_the_opening_had_to_be_collected_counts_by_itself(): void
    {
        $owed = $this->opens(owed: 60_000);
        $grant = $this->under(new GrantBefore(pendingIds: [$owed]));
        $this->assertSame([0, 100_000, 0, 0], $this->figures($grant));

        $this->collects($owed, 25_000);
        $this->assertSame([25_000, 75_000, 0, 25_000], $this->figures($grant));
        $second = $this->collects($owed, 36_000);
        $this->assertSame([61_000, 39_000, 0, 61_000], $this->figures($grant));

        $this->approved($this->year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-06-15 10:00:00');
        // What it settled is undone first, and the last of it settles nothing: it all came in of the grant
        $this->undoes($second, 35_000);
        $this->undoes($second, 1_000);

        $this->assertSame([25_000, 75_000, 0, 25_000], $this->figures($grant));
        $figures = app(GrantFiguresInterface::class);
        $this->assertSame([61_000, -36_000], [$figures->ofYear($this->year->id)[$grant->id]->received->cents, $figures->ofYear($next->id)[$grant->id]->received->cents]);
        $this->assertSame([61_000, 25_000], [$figures->untilYear($this->year->id)[$grant->id]->received->cents, $figures->untilYear($next->id)[$grant->id]->received->cents]);
    }

    public function test_what_was_collected_already_counts_once_the_pending_is_said_to_be_of_the_grant(): void
    {
        $owed = $this->opens(owed: 60_000);
        $grant = $this->under(new GrantBefore);
        $this->collects($owed, 60_000);
        $this->approved($this->year);
        $this->assertSame([0, 100_000, 0, 0], $this->figures($grant));

        $this->under(new GrantBefore(pendingIds: [$owed]), $grant);
        $this->assertSame([60_000, 40_000, 0, 60_000], $this->figures($grant));

        $this->under(new GrantBefore, $grant);
        $this->assertSame([0, 100_000, 0, 0], $this->figures($grant));
        $this->assertDatabaseHas('treasury_pendings', ['id' => $owed, 'grant_id' => null]);
    }

    public function test_an_entry_that_settles_it_is_not_shared_too_nor_asked_to_be(): void
    {
        $owed = $this->opens(owed: 60_000);
        $grant = $this->under(new GrantBefore(pendingIds: [$owed]));

        try {
            $this->anEntry(EntryKind::Income, 60_000, categoryId: $this->ofGrants(), grants: [$this->share($grant, GrantShareKind::Received, 60_000)], settles: $owed);
            $this->fail('It was counted twice');
        } catch (EntryRefusedException $refused) {
            $this->assertSame(EntryRefusal::SettlesAndShares, $refused->reason);
        }

        // Paid with more: the rest is of the grant as well, so nobody is asked which one it is of
        $this->collects($owed, 65_000, $grant->activityId);
        $this->assertSame(0, TreasuryEntryResource::grantUnshared(TreasuryEntryModel::query())->count());
        $account = app(GrantAccountInterface::class)->of($grant->id);
        $this->assertSame([[], 0, 65_000], [$account->otherIncome, $account->unshared->cents, $account->figures->received->cents]);
    }

    public function test_the_transparency_portal_is_told_all_that_came_in(): void
    {
        $owed = $this->opens(owed: 30_000);
        $this->under(new GrantBefore(Money::fromCents(40_000), Money::fromCents(10_000), [$owed]));
        $this->collects($owed, 30_000);

        $told = app(TreasuryReceivedGrants::class)->receivedGrants()[0];
        $this->assertSame([100_000, 70_000, 0], [$told->awardedCents, $told->receivedCents, $told->returnedCents]);
    }

    /**
     * 1.000 € that came in before, in the balance the year opened with
     */
    public function test_money_that_was_in_the_opening_is_neither_income_again_nor_to_be_collected(): void
    {
        $this->opens(100_000);
        $grant = $this->under(new GrantBefore(Money::fromCents(100_000)));
        $this->assertAccounts(['treasury' => 100_000], fund: 100_000, surplus: 0);

        $this->anEntry(cents: 30_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 30_000)]);
        $this->assertAccounts(['treasury' => 70_000], fund: 100_000, surplus: -30_000);

        // Giving some of it back costs what the opening had
        $this->anEntry(cents: 10_000, categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, 10_000)]);
        $this->assertAccounts(['treasury' => 60_000], fund: 100_000, surplus: -40_000);
    }

    /**
     * Awarded 1.000 €, of which 400 € were spent before and the opening had them to be collected
     */
    public function test_what_the_opening_had_to_be_collected_is_counted_once_in_every_balance(): void
    {
        $owed = $this->opens(50_000, 40_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(40_000), pendingIds: [$owed]));
        $this->anEntry(cents: 60_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 60_000)]);

        // Nothing collected yet: the 400 € of the opening and the 600 € spent since
        $this->assertAccounts(['overdrafts' => 10_000, 'receivables' => 40_000, 'grants_receivable' => 60_000], fund: 90_000, surplus: 0);
        $this->approved($this->year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-06-15 10:00:00');

        $this->collects($owed, 40_000, on: '2027-02-01');
        $this->anEntry(EntryKind::Income, 60_000, '2027-02-01', categoryId: $this->ofGrants(), grants: [$this->share($grant, GrantShareKind::Received, 60_000)]);
        $accounts = $this->assertAccounts(['treasury' => 90_000], fund: 90_000, surplus: 0, year: $next);
        $this->assertSame([100_000, 0], [$accounts->grants[0]->received->cents, $accounts->grants[0]->spent->cents]);
        $this->assertSame([100_000, 0, 100_000, 0], $this->figures($grant));
    }

    /** What had not been spent is owed in the opening, and each expense settles a part of it */
    public function test_money_the_opening_owed_is_spent_without_touching_the_result(): void
    {
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [$this->pending(PendingDirection::Payable, 'Ayuda sin gastar', 100_000)]));
        $grant = $this->under(new GrantBefore(Money::fromCents(100_000)));
        $this->assertAccounts(['treasury' => 100_000, 'payables' => 100_000], fund: 0, surplus: 0);

        $this->anEntry(cents: 30_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 30_000)], settles: TreasuryPendingModel::query()->sole()->id);
        $this->assertAccounts(['treasury' => 70_000, 'payables' => 70_000], fund: 0, surplus: 0);
        $this->assertSame([100_000, 0, 30_000, 70_000], $this->figures($grant));
    }

    /** The opening forgot that they were to be collected: the first year says it */
    public function test_what_was_spent_before_and_never_collected_is_told_as_to_be_collected(): void
    {
        $this->opens(50_000);
        $this->under(new GrantBefore(Money::fromCents(60_000), Money::fromCents(100_000)));

        $this->assertAccounts(['treasury' => 50_000, 'grants_receivable' => 40_000], fund: 50_000, surplus: 40_000);
    }

    /**
     * Said once the year is approved: its accounts stay as they were, and what they told wrong is put
     * right in the open one
     */
    #[DataProvider('saidLate')]
    public function test_what_is_said_after_a_year_is_approved_is_put_right_in_the_next_one(bool $isPending): void
    {
        $owed = $this->opens($isPending ? 50_000 : 100_000, $isPending ? 60_000 : 0);
        $grant = $this->under(new GrantBefore);
        $this->anEntry(cents: 40_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 40_000)]);

        if ($isPending) {
            $this->collects($owed, 60_000);
        }

        $this->approved($this->year);
        $stored = TreasuryAnnualAccountsModel::query()->sole()->figures;
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $bank = $isPending ? 70_000 : 60_000;
        $fund = $isPending ? 110_000 : 100_000;
        $this->assertBalances(['treasury' => $bank, 'grants_receivable' => 40_000], $next, $fund, 0, 0);

        $before = $isPending ? new GrantBefore(pendingIds: [$owed]) : new GrantBefore(Money::fromCents(100_000));
        $this->under($before, $grant);
        $this->assertBalances(['treasury' => $bank], $next, $fund, 0, -40_000);
        $this->assertSame($stored, TreasuryAnnualAccountsModel::query()->where('fiscal_year_id', $this->year->id)->sole()->figures);

        // And taken back, everything is as it was
        $this->under(new GrantBefore, $grant);
        $this->assertBalances(['treasury' => $bank, 'grants_receivable' => 40_000], $next, $fund, 0, 0);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function saidLate(): iterable
    {
        yield 'came in before' => [false];
        yield 'collected with a pending of the opening' => [true];
    }

    public function test_one_taken_out_after_the_accounts_told_it_is_still_put_right(): void
    {
        $this->opens(50_000);
        $grant = $this->under(new GrantBefore(Money::fromCents(60_000), Money::fromCents(100_000)));
        $this->approved($this->year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->under(new GrantBefore, $grant);

        $this->assertBalances(['treasury' => 50_000], $next, 50_000, 40_000, -40_000);
        // Deleted, nobody would say where the 400 € went
        $this->assertRefused(GrantRefusal::InAccounts, fn () => app(GrantServiceInterface::class)->delete($grant->id, null));
    }

    public function test_the_accounts_kept_before_it_was_there_are_still_read(): void
    {
        $this->opens(100_000);
        $grant = $this->under(new GrantBefore);
        $this->anEntry(cents: 40_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 40_000)]);
        $this->approved($this->year);
        $row = TreasuryAnnualAccountsModel::query()->sole();
        $figures = json_decode((string) $row->figures, true);
        $this->assertSame([2, 0], [$figures['format'], $figures['grants'][0]['already_cents']]);
        $figures['format'] = 1;
        unset($figures['grants'][0]['already_cents']);
        $row->update(['figures' => json_encode($figures)]);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->under(new GrantBefore(Money::fromCents(100_000)), $grant);

        $this->assertSame(0, app(ClosingServiceInterface::class)->show($this->year->id)->accounts->grants[0]->already->cents);
        $this->assertBalances(['treasury' => 60_000], $next, 100_000, 0, -40_000);
    }

    /** With a pending of the opening of the grant given up, and the grant closed */
    public function test_what_will_never_come_in_is_lost_once(): void
    {
        $owed = $this->opens(50_000, 40_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(40_000), pendingIds: [$owed]));
        $this->writeOff($owed, $this->year);

        $this->assertAccounts(['treasury' => 50_000], fund: 90_000, surplus: -40_000);
        $this->under(new GrantBefore(spent: Money::fromCents(40_000), pendingIds: [$owed]), $grant, GrantStatus::Closed);
        $this->assertAccounts(['treasury' => 50_000], fund: 90_000, surplus: -40_000);
        $this->assertSame([0, 100_000, 40_000, 0], $this->figures($grant));
    }

    /**
     * Awarded 1.000 €, 600 € spent before and still to be collected as it opened. This year 400 € more
     * are spent and 1.000 € come in, which settle the 600 €: the other 400 € came in of it too
     */
    public function test_what_comes_in_past_what_the_opening_had_is_of_the_grant_and_counts_once(): void
    {
        $owed = $this->opens(50_000, 60_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(60_000), pendingIds: [$owed]));
        $this->collects($owed, 100_000);

        // Not spent yet, it is owed
        $this->assertAccounts(['treasury' => 150_000, 'grants_unspent' => 40_000], fund: 110_000, surplus: 0);

        $this->spends($grant, 40_000);
        $this->assertAccounts(['treasury' => 110_000], fund: 110_000, surplus: 0);
        $this->assertSame([100_000, 0, 100_000, 0], $this->figures($grant));
    }

    /** The same in two times, and the second one undone the year after, in part and whole */
    public function test_past_what_was_left_after_collecting_a_part_and_undone_since(): void
    {
        $owed = $this->opens(50_000, 60_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(60_000), pendingIds: [$owed]));
        $this->collects($owed, 25_000);
        $second = $this->collects($owed, 75_000);
        $this->spends($grant, 40_000);
        $this->assertAccounts(['treasury' => 110_000], fund: 110_000, surplus: 0);

        $next = $this->nextYear();
        // What it settled is undone first
        $this->undoes($second, 35_000);
        $this->assertAccounts(['treasury' => 75_000, 'receivables' => 35_000], fund: 110_000, surplus: 0, year: $next);
        $this->undoes($second, 40_000);
        $this->assertAccounts(['treasury' => 35_000, 'receivables' => 35_000, 'grants_receivable' => 40_000], fund: 110_000, surplus: 0, year: $next);
    }

    /** More than what was granted: nobody gave the rest, and it is owed */
    public function test_what_comes_in_past_what_was_granted_is_owed(): void
    {
        $owed = $this->opens(50_000, 60_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(60_000), pendingIds: [$owed]));
        $this->collects($owed, 110_000);
        $this->spends($grant, 40_000);

        $this->assertAccounts(['treasury' => 120_000, 'grants_unspent' => 10_000], fund: 110_000, surplus: 0);
    }

    /** Said once the year is approved, which told what was over as any other income */
    public function test_what_came_in_past_it_is_put_right_when_the_pending_is_said_late(): void
    {
        $owed = $this->opens(50_000, 60_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(60_000)));
        $this->collects($owed, 100_000);
        $this->assertAccounts(['treasury' => 150_000, 'grants_receivable' => 60_000], fund: 110_000, surplus: 100_000);

        $next = $this->nextYear();
        $this->under(new GrantBefore(spent: Money::fromCents(60_000), pendingIds: [$owed]), $grant);
        $this->assertBalances(['treasury' => 150_000, 'grants_unspent' => 40_000], $next, 110_000, 100_000, -100_000);
    }

    /**
     * Awarded 1.000 €, 400 € spent before, given up in the first year, and they came in after all
     */
    public function test_what_was_given_up_and_comes_in_later_is_income_and_not_owed(): void
    {
        $owed = $this->opens(50_000, 40_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(40_000), pendingIds: [$owed]));
        $this->writeOff($owed, $this->year);
        $this->assertAccounts(['treasury' => 50_000], fund: 90_000, surplus: -40_000);

        $next = $this->nextYear();
        $this->receives($grant, 40_000);
        $this->assertBalances(['treasury' => 90_000], $next, 90_000, -40_000, 40_000);
        $this->assertSame([40_000, 60_000, 40_000, 0], $this->figures($grant));

        // What is spent since is to be collected but what may still be lost, until it comes in
        $this->spends($grant, 60_000, '2027-03-02');
        $this->assertBalances(['treasury' => 30_000, 'grants_receivable' => 20_000], $next, 90_000, -40_000, 0);
        $this->travelTo('2028-02-01 10:00:00');
        $this->approved($next);
        $third = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->receives($grant, 60_000, '2028-01-15');
        $this->assertBalances(['treasury' => 90_000], $third, 90_000, -40_000, 40_000);
    }

    /** What was given up never comes back as something to be collected because the rest came in */
    public function test_what_was_given_up_stays_so_when_only_the_rest_comes_in(): void
    {
        $owed = $this->opens(50_000, 40_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(40_000), pendingIds: [$owed]));
        $this->writeOff($owed, $this->year);
        $next = $this->nextYear();
        $this->spends($grant, 60_000, '2027-03-02');
        $this->receives($grant, 60_000);

        $this->assertBalances(['treasury' => 50_000], $next, 90_000, -40_000, 0);
    }

    /** Settled whole for less, and the rest came in after all */
    public function test_what_was_settled_for_less_and_comes_in_later_is_income_and_not_owed(): void
    {
        $owed = $this->opens(50_000, 60_000);
        $grant = $this->under(new GrantBefore(spent: Money::fromCents(60_000), pendingIds: [$owed]));
        $this->collects($owed, 45_000, whole: true);
        $this->assertAccounts(['treasury' => 95_000], fund: 110_000, surplus: -15_000);

        $next = $this->nextYear();
        $this->receives($grant, 15_000);
        $this->assertBalances(['treasury' => 110_000], $next, 110_000, -15_000, 15_000);
    }

    /** Given up once a part had come in, with the rest of what came in before not spent: that is owed no more than it was */
    public function test_giving_up_a_part_takes_nothing_from_what_the_opening_had_in_the_bank(): void
    {
        $owed = $this->opens(80_000, 40_000);
        $this->under(new GrantBefore(Money::fromCents(30_000), pendingIds: [$owed]));
        $this->collects($owed, 10_000);
        $this->writeOff($owed, $this->year);

        $this->assertAccounts(['treasury' => 90_000], fund: 120_000, surplus: -30_000);
    }

    /**
     * Awarded 1.000 €, collected and spent before, and cut to 800 € since: the other 200 € are to be given back
     */
    public function test_less_granted_after_all_makes_what_came_in_before_owed(): void
    {
        $this->opens(100_000);
        $before = new GrantBefore(Money::fromCents(100_000), Money::fromCents(100_000));
        $grant = $this->under($before);
        $this->under($before, $grant, granted: 80_000);
        $this->assertAccounts(['treasury' => 100_000, 'grants_unspent' => 20_000], fund: 100_000, surplus: -20_000);

        $next = $this->nextYear();
        $this->repays($grant, 20_000);
        $this->assertBalances(['treasury' => 80_000], $next, 100_000, -20_000, 0);
    }

    /** Closed, nothing else is expected, and what came in is what it was */
    public function test_less_granted_of_one_already_closed_is_not_owed(): void
    {
        $this->opens(100_000);
        $before = new GrantBefore(Money::fromCents(100_000), Money::fromCents(100_000));
        $this->under($before, $this->under($before, granted: 80_000), GrantStatus::Closed, 80_000);

        $this->assertAccounts(['treasury' => 100_000], fund: 100_000, surplus: 0);
    }

    /** Cut the year after what the opening had to be collected came in */
    public function test_less_granted_after_collecting_what_was_pending_is_owed_that_year(): void
    {
        $owed = $this->opens(50_000, 60_000);
        $before = new GrantBefore(Money::fromCents(40_000), Money::fromCents(100_000), [$owed]);
        $grant = $this->under($before);
        $this->collects($owed, 60_000);
        $this->assertAccounts(['treasury' => 110_000], fund: 110_000, surplus: 0);

        $next = $this->nextYear();
        $this->under($before, $grant, granted: 80_000);
        $this->assertBalances(['treasury' => 110_000, 'grants_unspent' => 20_000], $next, 110_000, 0, -20_000);
    }

    /** 400 € that came in before and 600 € since, of one cut to 300 € */
    public function test_less_granted_is_owed_of_before_and_of_the_ledger(): void
    {
        $this->opens(40_000);
        $before = new GrantBefore(Money::fromCents(40_000), Money::fromCents(40_000));
        $grant = $this->under($before);
        $this->receives($grant, 60_000, '2026-03-01');
        $this->spends($grant, 60_000);
        $this->under($before, $grant, granted: 30_000);

        $this->assertAccounts(['treasury' => 40_000, 'grants_unspent' => 70_000], fund: 40_000, surplus: -70_000);
    }

    /** What will not come in because it was cut is lost once, though it was given up as well */
    public function test_less_granted_and_what_was_pending_given_up_is_lost_once(): void
    {
        $owed = $this->opens(50_000, 40_000);
        $before = new GrantBefore(Money::fromCents(60_000), Money::fromCents(100_000), [$owed]);
        $grant = $this->under($before);
        $this->under($before, $grant, granted: 60_000);
        // Still pending in the balance, and the grant owes it: neither is there after all
        $this->assertAccounts(['treasury' => 50_000, 'receivables' => 40_000, 'grants_unspent' => 40_000], fund: 90_000, surplus: -40_000);

        $this->writeOff($owed, $this->year);
        $this->assertAccounts(['treasury' => 50_000], fund: 90_000, surplus: -40_000);
    }

    public function test_giving_back_in_a_later_year_what_the_opening_had_costs_then(): void
    {
        $this->opens(100_000);
        $grant = $this->under(new GrantBefore(Money::fromCents(100_000)));
        $next = $this->nextYear();
        $this->repays($grant, 40_000);

        $this->assertBalances(['treasury' => 60_000], $next, 100_000, 0, -40_000);
    }

    /** As the guide says: given back as any other, and what the opening owed, given up */
    public function test_money_the_opening_owed_is_given_back_without_touching_the_result(): void
    {
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [$this->pending(PendingDirection::Payable, 'Ayuda sin gastar', 100_000)]));
        $grant = $this->under(new GrantBefore(Money::fromCents(100_000)));
        $payable = TreasuryPendingModel::query()->sole()->id;
        $this->anEntry(cents: 30_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 30_000)], settles: $payable);
        $this->repays($grant, 70_000, '2026-04-01');
        $this->writeOff($payable, $this->year, 'Otros ingresos', 'Devuelto');

        $this->assertAccounts([], fund: 0, surplus: 0);
        $this->assertSame([100_000, 0, 30_000, 0], $this->figures($grant));
    }

    /**
     * Opened with the wrong year: what was before that day is not what was before the right one
     */
    public function test_what_was_before_goes_with_the_first_year_and_its_history_keeps_it(): void
    {
        $owed = $this->opens(100_000, 60_000);
        $grant = $this->under(new GrantBefore(Money::fromCents(40_000), Money::fromCents(20_000), [$owed]));
        $only = $this->under(new GrantBefore(pendingIds: []));
        app(FiscalYearServiceInterface::class)->delete($this->year->id, null);

        $this->assertSame([0, 100_000, 0, 0], $this->figures($grant));
        $this->assertSame(['received_before: 40000 → -', 'spent_before: 20000 → -', 'opening_pendings: Subvención de 2025 → -'], $this->history(ChangeSubject::Grant, $grant->id)[1][2]);
        $this->assertCount(1, $this->history(ChangeSubject::Grant, $only->id));

        // Now in the ledger, it counts once
        $this->year = $this->firstYear('2025-01-01', $this->opening([$this->bank->id => 0]));
        $this->receives($grant, 40_000, '2025-11-01');
        $this->assertSame([40_000, 60_000, 0, 40_000], $this->figures($grant));
        app(GrantServiceInterface::class)->update($grant->id, $this->grantData($grant->activityId, data: ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'notes' => 'Otra']), app(GrantRepositoryInterface::class)->find($grant->id)?->fingerprint() ?? '', null);
    }

    /** Two pendings called the same are still two */
    public function test_another_pending_with_the_same_concept_is_a_change(): void
    {
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [
            $this->pending(PendingDirection::Receivable, 'Subvención', 60_000),
            $this->pending(PendingDirection::Receivable, 'Subvención', 40_000),
        ]));
        [$one, $other] = TreasuryPendingModel::query()->orderBy('id')->pluck('id')->all();
        $grant = $this->under(new GrantBefore(pendingIds: [$one]));
        $this->under(new GrantBefore(pendingIds: [$other]), $grant);

        $this->assertDatabaseHas('treasury_pendings', ['id' => $one, 'grant_id' => null]);
        $this->assertDatabaseHas('treasury_pendings', ['id' => $other, 'grant_id' => $grant->id]);
        $this->assertSame(['opening_pendings: Subvención (1) → Subvención (2)'], $this->history(ChangeSubject::Grant, $grant->id)[1][2]);
    }

    public function test_undoing_the_migration_leaves_pendings_the_version_before_reads(): void
    {
        $owed = $this->opens(owed: 60_000);
        $this->under(new GrantBefore(pendingIds: [$owed]));
        $migration = require dirname(__DIR__, 2).'/database/migrations/2027_01_04_000001_add_before_to_treasury_grants_table.php';
        $migration->down();

        $this->assertDatabaseHas('treasury_pendings', ['id' => $owed, 'grant_id' => null]);
        $migration->up();
    }

    public function test_the_account_to_justify_it_tells_both_and_what_is_to_be_added_by_hand(): void
    {
        $owed = $this->opens(owed: 30_000);
        $grant = $this->under(new GrantBefore(Money::fromCents(50_000), Money::fromCents(40_000), [$owed]));
        $this->collects($owed, 30_000);
        $this->anEntry(cents: 60_000, on: '2026-04-01', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 60_000)]);
        $account = app(GrantAccountInterface::class)->of($grant->id);

        $this->assertSame([[null, 50_000], ['2026-03-01', 30_000]], array_map(static fn (GrantMovementDTO $movement): array => [$movement->on?->format('Y-m-d'), $movement->amount->cents], $account->movements));
        $this->assertSame([80_000, 100_000, 0], [$account->figures->received->cents, $account->figures->spent->cents, $account->figures->left()->cents]);
        // The expenses are those of the ledger, and what was spent before is no reason to say that it gets too much
        $this->assertSame(60_000, $account->cost()->cents);
        $notices = array_map(static fn ($notice): GrantNotice => $notice->kind, $account->notices(new DateTimeImmutable('2027-01-15')));
        $this->assertNotContains(GrantNotice::OverCost, $notices);

        // Nor in the account of another of the same activity
        $other = $this->aGrant($grant->activityId, reference: '2026/15');
        $this->anEntry(cents: 100_000, on: '2026-04-02', activityId: $grant->activityId, grants: [$this->share($other, GrantShareKind::Spent, 100_000)]);
        $account = app(GrantAccountInterface::class)->of($other->id);
        $this->assertSame([], $account->otherIncome);
        $this->assertNotContains(GrantNotice::OverCost, array_map(static fn ($notice): GrantNotice => $notice->kind, $account->notices(new DateTimeImmutable('2027-01-15'))));
    }

    public function test_it_is_refused_where_there_is_nothing_before(): void
    {
        $said = new GrantBefore(Money::fromCents(100));
        $this->assertRefused(GrantRefusal::NotBefore, fn () => $this->under($said));
        $owed = $this->opens(owed: 60_000);
        $this->assertRefused(GrantRefusal::NotBefore, fn () => app(GrantServiceInterface::class)->create($this->grantData($this->anActivity('Otra')->id, data: ['grantedOn' => new DateTimeImmutable('2026-01-01'), 'before' => $said]), null));

        foreach ([GrantStatus::Requested, GrantStatus::Rejected] as $status) {
            $this->assertRefused(GrantRefusal::HasBefore, fn () => app(GrantServiceInterface::class)->create($this->grantData($this->anActivity('Otra '.$status->value)->id, $status, ['before' => $said]), null));
        }

        $grant = $this->under(new GrantBefore($said->received, pendingIds: [$owed]));
        $this->assertRefused(GrantRefusal::HasBefore, fn () => app(GrantServiceInterface::class)->delete($grant->id, null));
        $this->under(new GrantBefore, $grant);
        app(GrantServiceInterface::class)->delete($grant->id, null);
        $this->assertDatabaseCount('treasury_grants', 0);
    }

    public function test_only_what_the_opening_had_and_is_of_no_other_grant_is_taken(): void
    {
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [
            $this->pending(PendingDirection::Receivable, 'Subvención de 2025', 60_000),
        ]));
        $id = static fn (string $concept): string => TreasuryPendingModel::query()->where('concept', $concept)->sole()->id;
        $later = $this->aPending($this->year, PendingDirection::Receivable, concept: 'Rifa')->id;

        foreach ([$later, 'no-existe'] as $wrong) {
            $this->assertRefused(GrantRefusal::PendingUnavailable, fn () => $this->under(new GrantBefore(pendingIds: [$wrong])));
        }

        $grant = $this->under(new GrantBefore(pendingIds: [$id('Subvención de 2025')]));
        $this->assertRefused(GrantRefusal::PendingUnavailable, fn () => $this->under(new GrantBefore(pendingIds: [$id('Subvención de 2025')])));

        // Saved again as it is, it is still its own
        $this->under(new GrantBefore(Money::fromCents(100), pendingIds: [$id('Subvención de 2025')]), $grant);
        $this->assertDatabaseHas('treasury_pendings', ['concept' => 'Subvención de 2025', 'grant_id' => $grant->id]);
    }

    public function test_the_opening_keeps_what_a_grant_says_is_its_own(): void
    {
        $owed = $this->opens(owed: 60_000);
        $grant = $this->under(new GrantBefore(pendingIds: [$owed]));
        $openings = app(OpeningServiceInterface::class);
        $with = fn (Pending ...$pendings) => $this->opening([$this->bank->id => 100_000], [], array_values($pendings));

        foreach ([$with(), $with($this->pending(PendingDirection::Payable, 'Subvención de 2025', 60_000, $owed))] as $opening) {
            try {
                $this->correct($opening);
                $this->fail('It was taken away');
            } catch (OpeningRefusedException $refused) {
                $this->assertSame(OpeningRefusal::PendingOfGrant, $refused->reason);
            }
        }

        $this->correct($with($this->pending(PendingDirection::Receivable, 'Ayuda de 2025', 70_000, $owed)));
        $this->assertDatabaseHas('treasury_pendings', ['id' => $owed, 'concept' => 'Ayuda de 2025', 'grant_id' => $grant->id]);
        $this->assertCount(1, $openings->current()->pendings ?? []);
    }

    /**
     * What was left without spending is what came in and what was to come, less what was spent
     */
    public function test_what_was_left_is_never_more_than_it_was(): void
    {
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [
            $this->pending(PendingDirection::Receivable, 'Segundo pago', 20_000),
            $this->pending(PendingDirection::Payable, 'Sin gastar', 40_000),
            $this->pending(PendingDirection::Payable, 'Más sin gastar', 5_000),
        ]));
        [$toCome, $left, $more] = [$this->pendingCalled('Segundo pago'), $this->pendingCalled('Sin gastar'), $this->pendingCalled('Más sin gastar')];
        $before = static fn (int $came, string ...$pendings): GrantBefore => new GrantBefore(Money::fromCents($came), Money::fromCents(60_000), array_values($pendings));

        $this->assertRefused(GrantRefusal::PendingOverLeft, fn () => $this->under($before(99_999, $left)));
        $this->assertRefused(GrantRefusal::PendingOverLeft, fn () => $this->under(new GrantBefore(pendingIds: [$left])));
        $this->assertRefused(GrantRefusal::PendingOverLeft, fn () => $this->under($before(80_000, $toCome, $left, $more)));

        $grant = $this->under($before(85_000, $toCome, $left, $more));
        $this->assertRefused(GrantRefusal::PendingUnavailable, fn () => $this->under($before(100_000, $left)));
        // While the opening can be corrected, both say the same
        $this->assertRefused(GrantRefusal::PendingOverLeft, fn () => $this->under($before(84_999, $toCome, $left, $more), $grant));

        // Afterwards what is left over is given up instead, and nothing else can be added to it
        $this->under($before(85_000, $toCome, $left), $grant);
        $this->approved($this->year);
        $this->under($before(50_000, $toCome, $left), $grant);
        $this->assertRefused(GrantRefusal::PendingOverLeft, fn () => $this->under($before(50_000, $toCome, $left, $more), $grant));
    }

    public function test_what_was_left_stays_of_the_grant_once_an_entry_settles_it(): void
    {
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [$this->pending(PendingDirection::Payable, 'Sin gastar', 40_000)]));
        $left = $this->pendingCalled('Sin gastar');
        $before = static fn (string ...$pendings): GrantBefore => new GrantBefore(Money::fromCents(100_000), Money::fromCents(60_000), array_values($pendings));
        $grant = $this->under($before($left));
        $this->under($before(), $grant);
        $this->under($before($left), $grant);

        $entry = $this->anEntry(cents: 10_000, on: '2026-03-01', grants: [$this->share($grant, GrantShareKind::Spent, 10_000)], settles: $left);
        $this->assertRefused(GrantRefusal::PendingInUse, fn () => $this->under($before(), $grant));

        $this->deleteEntry($entry->id);
        $this->under($before(), $grant);
        $this->assertDatabaseHas('treasury_pendings', ['id' => $left, 'grant_id' => null]);
    }

    public function test_the_opening_never_says_more_than_was_left(): void
    {
        $with = fn (int $toPay, ?string $id = null, PendingDirection $direction = PendingDirection::Payable): Opening => $this->opening([$this->bank->id => 100_000], [], [$this->pending($direction, 'Sin gastar', $toPay, $id)]);
        $this->year = $this->firstYear(opening: $with(40_000));
        $left = $this->pendingCalled('Sin gastar');
        $this->under(new GrantBefore(Money::fromCents(100_000), Money::fromCents(60_000), [$left]));

        foreach ([[$with(40_001, $left), OpeningRefusal::PendingOverLeft], [$with(40_000), OpeningRefusal::PendingOfGrant], [$with(40_000, $left, PendingDirection::Receivable), OpeningRefusal::PendingOfGrant]] as [$opening, $reason]) {
            $this->assertThrows(fn () => $this->correct($opening), static fn (Throwable $e): bool => $e instanceof OpeningRefusedException && $e->reason === $reason);
        }

        $this->correct($with(30_000, $left));
        $this->assertSame(30_000, $this->leftOf($left));
    }

    public function test_its_history_says_what_was_before(): void
    {
        $owed = $this->opens(owed: 60_000);
        $grant = $this->under(new GrantBefore);
        $this->under(new GrantBefore(Money::fromCents(70_000), Money::fromCents(20_000), [$owed]), $grant);

        $this->assertSame(
            ['received_before: - → 70000', 'spent_before: - → 20000', 'opening_pendings: - → Subvención de 2025'],
            $this->history(ChangeSubject::Grant, $grant->id)[1][2],
        );
    }

    /**
     * Somebody changed it meanwhile: the second one never undoes the first
     */
    public function test_two_that_say_it_at_once_do_not_undo_each_other(): void
    {
        $this->opens();
        $grant = $this->under(new GrantBefore);
        $read = $grant->fingerprint();
        $this->under(new GrantBefore(Money::fromCents(100)), $grant);

        $this->assertRefused(GrantRefusal::ChangedMeanwhile, fn () => app(GrantServiceInterface::class)->update($grant->id, $this->grantData($grant->activityId), $read, null));
    }

    #[DataProvider('impossible')]
    public function test_what_was_before_is_above_zero(int $cents): void
    {
        $this->expectException(InvalidArgumentException::class);

        new GrantBefore(Money::fromCents($cents));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function impossible(): iterable
    {
        yield 'nothing' => [0];
        yield 'below zero' => [-1];
        yield 'past the cap' => [Money::MAX_CENTS + 1];
    }

    /**
     * The first year, of 2026
     *
     * @return string the id of what was to be collected, if anything was
     */
    private function opens(int $bank = 100_000, int $owed = 0): string
    {
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => $bank], [], $owed === 0 ? [] : [$this->pending(PendingDirection::Receivable, 'Subvención de 2025', $owed)]));

        return (string) TreasuryPendingModel::query()->first()?->id;
    }

    /**
     * One granted in 2025, with that said of what there was before
     */
    private function under(GrantBefore $before, ?Grant $grant = null, GrantStatus $status = GrantStatus::Granted, int $granted = 100_000): Grant
    {
        $data = $this->grantData($grant->activityId ?? $this->anActivity('Jornadas '.uniqid())->id, $status, ['granted' => Money::fromCents($granted), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => $before]);

        return $grant instanceof Grant ? $this->closeGrant($grant->id, $data) : app(GrantServiceInterface::class)->create($data, null);
    }

    private function collects(string $owed, int $cents, ?string $activityId = null, string $on = '2026-03-01', bool $whole = false): Entry
    {
        return $this->anEntry(EntryKind::Income, $cents, $on, categoryId: $this->ofGrants(), activityId: $activityId, settles: $owed, whole: $whole);
    }

    private function receives(Grant $grant, int $cents, string $on = '2027-03-01'): void
    {
        $this->anEntry(EntryKind::Income, $cents, $on, categoryId: $this->ofGrants(), grants: [$this->share($grant, GrantShareKind::Received, $cents)]);
    }

    private function spends(Grant $grant, int $cents, string $on = '2026-03-02'): void
    {
        $this->anEntry(cents: $cents, on: $on, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, $cents)]);
    }

    private function repays(Grant $grant, int $cents, string $on = '2027-03-01'): void
    {
        $this->anEntry(cents: $cents, on: $on, categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, $cents)]);
    }

    /**
     * The first one approved and the following one open, in the middle of it
     */
    private function nextYear(): FiscalYear
    {
        $this->approved($this->year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-06-15 10:00:00');

        return $next;
    }

    private function undoes(Entry $entry, int $cents): void
    {
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-03-01'), Money::fromCents($cents), 'Contraasiento', 'No llegó'));
    }

    private function ofGrants(): string
    {
        return $this->usual('Subvenciones de la actividad');
    }

    /**
     * @return array{int, int|null, int, int} what came in, what is to come, what was spent and what is left
     */
    private function figures(Grant $grant): array
    {
        $figures = app(GrantFiguresInterface::class)->of($grant->id);
        $this->assertEquals($figures, $this->fromSeveral($grant), 'Alone and among others they are the same');

        return [$figures->received->cents, $figures->pending()?->cents, $figures->spent->cents, $figures->left()->cents];
    }

    private function fromSeveral(Grant $grant): GrantFiguresDTO
    {
        return app(GrantFiguresInterface::class)->ofEach([$this->aGrant()->id, $grant->id])[$grant->id];
    }

    /**
     * With nothing left of any year before
     *
     * @param  array<string, int>  $items  what each section of the balance sheet adds up to
     */
    private function assertAccounts(array $items, int $fund, int $surplus, ?FiscalYear $year = null): AnnualAccounts
    {
        return $this->assertBalances($items, $year ?? $this->year, $fund, 0, $surplus);
    }

    /**
     * @param  array<string, int>  $items
     */
    private function assertBalances(array $items, FiscalYear $year, int $fund, int $earlier, int $surplus): AnnualAccounts
    {
        $accounts = app(ClosingServiceInterface::class)->show($year->id)->accounts;
        $sections = [];

        foreach ($accounts->balance->items as $item) {
            $sections[$item->section->value] = ($sections[$item->section->value] ?? 0) + $item->amount->cents;
        }

        $this->assertSame([$items, $fund, $earlier, $surplus, 0], [
            $sections, $accounts->balance->socialFund->cents, $accounts->balance->earlierSurplus->cents, $accounts->balance->surplus->cents, $accounts->balance->gap()->cents,
        ]);

        return $accounts;
    }

    private function assertRefused(GrantRefusal $reason, Closure $do): void
    {
        try {
            $do();
            $this->fail('It was not refused: '.$reason->value);
        } catch (GrantRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
