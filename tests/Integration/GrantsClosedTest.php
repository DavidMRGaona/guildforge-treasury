<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\GrantLeavesMoneyException;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * A grant closed with money that was neither spent nor given back (treasury#69): it is no debt any more
 * but income of the first year not closed yet, once whoever closes it has taken it
 */
final class GrantsClosedTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /**
     * Worked out by hand, in euros. The result of a year is its income, which is what is earned of the
     * grant, less what is spent and what giving back costs. Of each step: what comes `in`, goes `out` and is
     * given `back`, what is granted after a `cut`, whether it is `closed` or `open` again, and whether what the
     * opening had to be paid is `givenUp`.
     *
     * @return iterable<string, array{array<string, int|bool>, list<array<string, int|bool>>, list<array{int, int}>}> what is said, what happens
     *                                                                                                                each year, and what is owed at its end and its result
     */
    public static function table(): iterable
    {
        $spent = ['in' => 1_000, 'out' => 600];

        // 1.000 € less 600 € spent: 400 € are income of the year, and of no other
        yield 'closed the same year' => [[], [[...$spent, 'closed' => true], []], [[0, 400], [0, 0]]];
        // The approved year said 400 € owed, and stays so
        yield 'closed once its year is approved' => [[], [$spent, ['closed' => true], []], [[400, 0], [0, 400], [0, 0]]];
        yield 'closed the year after, with both open' => [['stayOpen' => true], [$spent, ['closed' => true]], [[0, 400], [0, 0]]];
        yield 'not closed' => [[], [$spent, []], [[400, 0], [400, 0]]];
        yield 'closed with nothing left' => [[], [['in' => 1_000, 'out' => 1_000, 'closed' => true], []], [[0, 0], [0, 0]]];
        // It counted already, so owing it again is a loss; giving it back then is not
        yield 'open again once it counted' => [[], [[...$spent, 'closed' => true], ['open' => true], ['back' => 400]], [[0, 400], [400, -400], [0, 0]]];
        yield 'open again, given back and closed' => [[], [[...$spent, 'closed' => true], ['open' => true, 'back' => 400, 'closed' => true]], [[0, 400], [0, -400]]];
        yield 'a part given back before closing it' => [[], [$spent, ['back' => 100, 'closed' => true]], [[400, 0], [0, 300]]];
        // Of the 400 € that were not spent in 2026, 300 € are the year after: only 100 € are left over
        yield 'a part spent the year after, with both open' => [['stayOpen' => true], [$spent, ['out' => 300, 'closed' => true]], [[300, 100], [0, 0]]];
        yield 'closed with something it pays for still to be paid' => [[], [[...$spent, 'toBePaid' => 300, 'closed' => true], []], [[0, 100], [0, 0]]];
        // 900 € spent and 600 € granted after all: the 400 € over them were owed
        yield 'cut, and closed without giving anything back' => [[], [['in' => 1_000, 'out' => 900, 'cut' => 600], ['closed' => true]], [[400, -300], [0, 400]]];

        // What the opening had is in the social fund, spent or not
        $before = ['came' => 1_000, 'spent' => 600];
        yield 'left over of the opening' => [$before, [['closed' => true], []], [[0, 0], [0, 0]]];
        yield 'left over of the opening, that had it to be paid' => [[...$before, 'toPay' => 400], [['closed' => true], []], [[0, 0], [0, 0]]];
        // Nobody claims it, so it is given up and is income then
        yield 'left over of the opening, to be paid until it was given up' => [[...$before, 'toPay' => 400], [['closed' => true], ['givenUp' => true]], [[0, 0], [0, 400]]];
        // Claimed once it was closed: only what the opening did not have to be paid costs
        $back = ['open' => true, 'back' => 400, 'closed' => true];
        yield 'left over of the opening, given back once closed' => [$before, [['closed' => true], $back], [[0, 0], [0, -400]]];
        yield 'left over of the opening, to be paid, given back once closed' => [[...$before, 'toPay' => 400], [['closed' => true], [...$back, 'givenUp' => true]], [[0, 0], [0, 0]]];
        yield 'left over of the opening and of since' => [['came' => 1_000, 'spent' => 300, 'granted' => 1_500], [['in' => 500, 'closed' => true], []], [[0, 500], [0, 0]]];
    }

    /**
     * @param  array<string, int|bool>  $said
     * @param  list<array<string, int|bool>>  $steps
     * @param  list<array{int, int}>  $told
     */
    #[DataProvider('table')]
    public function test_what_is_owed_and_the_result_of_each_year(array $said, array $steps, array $told): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $toPay = (int) ($said['toPay'] ?? 0);
        $years = [$this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], $toPay === 0 ? [] : [$this->pending(PendingDirection::Payable, 'Sin gastar', $toPay * 100)]))];
        $granted = (int) ($said['granted'] ?? 1_000);
        $activity = $this->anActivity()->id;
        $data = fn (GrantStatus $status, int $granted): GrantDataDTO => $this->grantData($activity, $status, [
            'granted' => $this->euros($granted), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore($this->euros((int) ($said['came'] ?? 0)), $this->euros((int) ($said['spent'] ?? 0))),
        ]);
        $grant = app(GrantServiceInterface::class)->create($data(GrantStatus::Granted, $granted), null);

        foreach ($steps as $number => $step) {
            if ($number > 0) {
                ($said['stayOpen'] ?? false) ? null : $this->approved($years[$number - 1]);
                $this->travelTo((2026 + $number).'-06-15 10:00:00');
                $years[] = app(FiscalYearServiceInterface::class)->openNext(null);
            }

            $granted = (int) ($step['cut'] ?? $granted);

            if (isset($step['cut']) || isset($step['open'])) {
                $this->editGrant($grant->id, $data(GrantStatus::Granted, $granted));
            }

            $this->moves($grant, $step, $years[$number], (2026 + $number).'-02-01');

            if (isset($step['closed'])) {
                $this->closeGrant($grant->id, $data(GrantStatus::Closed, $granted));
            }

            if (isset($step['givenUp'])) {
                $this->writeOff(TreasuryPendingModel::query()->sole()->id, $years[$number], 'Otros ingresos');
            }
        }

        $this->assertSame($told, array_map($this->told(...), $years));
        // What the opening had to be paid stays there until somebody gives it up
        $this->assertSame($toPay * 100, (int) TreasuryPendingModel::query()->where('concept', 'Sin gastar')->sum('amount_cents'));
    }

    /** The copy of a closed year is what the assembly will see */
    public function test_a_closed_year_keeps_what_it_said(): void
    {
        [$year, $grant] = $this->withMoneyLeft();
        $this->closed($year);
        $this->travelTo('2027-02-15 10:00:00');
        $next = app(FiscalYearServiceInterface::class)->openNext(null);

        $this->closeGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));

        $this->assertSame([[400, 0], [0, 400]], [$this->told($year), $this->told($next)]);
    }

    public function test_it_is_not_closed_until_what_is_left_is_taken(): void
    {
        [, $grant] = $this->withMoneyLeft();
        $close = fn (?MoneyLeftOver $taken): Grant => $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed, ['acceptedLeft' => $taken]));

        foreach ([null, $this->left(39_999), $this->left(0, 40_000)] as $taken) {
            $this->assertSame([40_000, 0, 0, 0], $this->asked(static fn () => $close($taken)));
            $this->assertEquals($grant, app(GrantRepositoryInterface::class)->find($grant->id));
        }

        $close($this->left(40_000));
        $this->assertSame(GrantStatus::Closed, app(GrantRepositoryInterface::class)->find($grant->id)?->status);

        // Closed already, its notes change without asking again
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed, ['notes' => 'Archivada en papel']));
        $this->assertDatabaseHas('treasury_grants', ['id' => $grant->id, 'notes' => 'Archivada en papel']);
    }

    /** What is asked is of the grant as it is being saved, not as it was */
    public function test_it_tells_apart_what_the_opening_had(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->firstYear();
        $data = fn (int $spent): GrantDataDTO => $this->grantData($this->anActivity('Jornadas '.$spent)->id, GrantStatus::Closed, [
            'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents($spent)),
        ]);

        $this->assertSame([0, 40_000, 0, 0], $this->asked(static fn (): Grant => app(GrantServiceInterface::class)->create($data(60_000), null)));
        $this->assertDatabaseCount('treasury_grants', 0);
        $this->assertSame(GrantStatus::Closed, app(GrantServiceInterface::class)->create($data(100_000), null)->status);
    }

    /**
     * What the opening had still to be collected never came in: it is told apart, and nobody can claim it
     *
     * @param  list<int>  $shared  what comes in besides, in euros
     * @param  array{int, int, int, int}  $asked
     * @param  array{int, int}  $told
     */
    #[DataProvider('stillToBeCollected')]
    public function test_what_the_opening_had_and_nobody_collected_is_not_money_left(int $spent, array $shared, array $asked, array $told, int $onceGivenUp): void
    {
        [$year, $grant, $data, $pendingId] = $this->withSomethingToBeCollected(1_000);
        $this->anEntry(EntryKind::Income, 60_000, '2026-02-01', categoryId: $this->usual('Subvenciones de la actividad'), settles: $pendingId);
        $this->moves($grant, ['out' => $spent], $year, '2026-02-01');
        array_walk($shared, fn (int $euros) => $this->moves($grant, ['in' => $euros], $year, '2026-02-01'));

        $this->assertSame($asked, $this->asked(fn (): Grant => $this->editGrant($grant->id, $data(GrantStatus::Closed))));

        $this->closeGrant($grant->id, $data(GrantStatus::Closed));
        $this->assertSame($told, $this->told($year));
        $this->writeOff($pendingId, $year);
        $this->assertSame([0, $onceGivenUp], $this->told($year));
    }

    /**
     * Of the 1.000 € that were to be collected, 600 € came in
     *
     * @return iterable<string, array{int, list<int>, array{int, int, int, int}, array{int, int}, int}> what is asked is in cents: real money that will
     *                                                                                                  count, of the opening, still to come and how much
     *                                                                                                  of that will count
     */
    public static function stillToBeCollected(): iterable
    {
        yield 'all that came in was spent' => [600, [], [0, 0, 40_000, 0], [0, -600], -1_000];
        yield 'more was spent than came in' => [1_000, [300], [0, 0, 40_000, 30_000], [0, -700], -1_100];
        yield 'a part of what came in was not spent' => [500, [], [0, 10_000, 40_000, 0], [0, -500], -900];
        yield 'money left and something still to come' => [1_000, [500], [10_000, 0, 40_000, 40_000], [0, -500], -900];
    }

    /** Two years open: what waits to be paid in the second is still owed by the first */
    public function test_what_is_to_be_paid_the_year_after_is_still_owed(): void
    {
        [$year, $grant] = $this->withMoneyLeft();
        $this->travelTo('2027-06-15 10:00:00');
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->aPending($next, cents: 30_000, activityId: $grant->activityId, grantId: $grant->id);

        $this->closeGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));

        $this->assertSame([[300, 100], [0, 0]], [$this->told($year), $this->told($next)]);
    }

    /** What is given up in the second takes nothing from what the first had left */
    public function test_what_is_given_up_the_year_after_is_not_taken_from_what_was_left(): void
    {
        [$year, $grant, $data, $pendingId] = $this->withSomethingToBeCollected(2_000);
        $this->moves($grant, ['in' => 600, 'out' => 500], $year, '2026-02-01');
        $this->travelTo('2027-06-15 10:00:00');
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->writeOff($pendingId, $next);

        $this->closeGrant($grant->id, $data(GrantStatus::Closed));

        $this->assertSame(500, $this->told($year)[0]);
        $this->assertSame(0, $this->told($next)[0]);
    }

    /** Closed already, it is asked again only when what is said now leaves more */
    public function test_one_already_closed_asks_again_when_there_is_more_left(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->firstYear();
        $activity = $this->anActivity()->id;
        $data = fn (int $spent): GrantDataDTO => $this->grantData($activity, GrantStatus::Closed, [
            'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents($spent)),
        ]);
        $grant = app(GrantServiceInterface::class)->create($data(100_000), null);

        $this->assertSame([0, 40_000, 0, 0], $this->asked(fn (): Grant => $this->editGrant($grant->id, $data(60_000))));
        $this->assertEquals($grant, app(GrantRepositoryInterface::class)->find($grant->id));

        $this->closeGrant($grant->id, $data(60_000));
        // Less than what was taken already
        $this->assertSame(70_000, $this->editGrant($grant->id, $data(70_000))->before->spent?->cents);
    }

    /**
     * @param  callable(): mixed  $close
     * @return array{int, int, int, int} in cents: what counts, what was of the opening, what is still to come and what counts of that
     */
    private function asked(callable $close): array
    {
        try {
            $close();
        } catch (GrantLeavesMoneyException $asked) {
            return array_values($asked->left->toArray());
        }

        $this->fail('It was closed without asking');
    }

    /**
     * @return array{FiscalYear, Grant, Closure(GrantStatus): GrantDataDTO, string} with 1.000 € that the opening had to be collected
     */
    private function withSomethingToBeCollected(int $granted): array
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [$this->pending(PendingDirection::Receivable, 'Subvención', 100_000)]));
        $pendingId = TreasuryPendingModel::query()->sole()->id;
        $activity = $this->anActivity()->id;
        $data = fn (GrantStatus $status): GrantDataDTO => $this->grantData($activity, $status, [
            'granted' => $this->euros($granted), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(null, null, [$pendingId]),
        ]);

        return [$year, app(GrantServiceInterface::class)->create($data(GrantStatus::Granted), null), $data, $pendingId];
    }

    private function left(int $letGo, int $ofTheOpening = 0): MoneyLeftOver
    {
        return MoneyLeftOver::of(Money::fromCents($letGo), Money::fromCents($ofTheOpening), Money::zero());
    }

    /**
     * @return array{FiscalYear, Grant} with 1.000 € received and 600 € spent
     */
    private function withMoneyLeft(): array
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear();
        $grant = $this->aGrant();
        $this->moves($grant, ['in' => 1_000, 'out' => 600], $year, '2026-02-01');

        return [$year, $grant];
    }

    /**
     * @param  array<string, int|bool>  $step
     */
    private function moves(Grant $grant, array $step, FiscalYear $year, string $on): void
    {
        $cents = static fn (string $key): int => (int) ($step[$key] ?? 0) * 100;

        if ($cents('in') > 0) {
            $this->anEntry(EntryKind::Income, $cents('in'), $on, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, $cents('in'))]);
        }

        if ($cents('out') > 0) {
            $this->anEntry(cents: $cents('out'), on: $on, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, $cents('out'))]);
        }

        if ($cents('back') > 0) {
            $this->anEntry(cents: $cents('back'), on: $on, categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, $cents('back'))]);
        }

        if ($cents('toBePaid') > 0) {
            $this->aPending($year, cents: $cents('toBePaid'), activityId: $grant->activityId, grantId: $grant->id);
        }
    }

    private function euros(int $euros): ?Money
    {
        return $euros === 0 ? null : Money::fromCents($euros * 100);
    }

    /**
     * @return array{int, int} in euros: what is owed of the grant, to be collected when below zero, and the result
     */
    private function told(FiscalYear $year): array
    {
        $balance = app(ClosingServiceInterface::class)->show($year->id)->accounts->balance;
        $sum = static fn (BalanceSection $section): int => array_sum(array_map(static fn (BalanceItem $item): int => $item->amount->cents, $balance->of($section)));
        $this->assertSame(0, $balance->gap()->cents);

        return [intdiv($sum(BalanceSection::GrantsUnspent) - $sum(BalanceSection::GrantsReceivable), 100), intdiv($balance->surplus->cents, 100)];
    }
}
