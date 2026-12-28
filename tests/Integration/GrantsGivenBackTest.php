<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\ActivityOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Money of a grant that was left when the first year opened, said there as something to be paid and in its
 * page to be of it, and given back since by entries that settle it. A grant of 1.000 €, all of it come in before.
 *
 * Every figure was worked out by hand, in euros. What is owed in all is what was kept (what came in
 * less what was given back) over what may be: what was spent, up to what was granted. What is still
 * pending says a part of it, and the grant the rest. The result is what the money moved less what the
 * debt grew.
 */
final class GrantsGivenBackTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /**
     * Of each year: `back` is given back settling what is pending, with `interest` in the same entry and
     * `whole` when nothing is left after it. `loose` is given back without saying it. `out` is spent
     * settling it, `in` comes in and `cut` is what was granted after all. `undo` is which `back` or `loose`
     * is undone, from 0, and how much of it, with how much of that was the grant's.
     *
     * @return iterable<string, array{int, list<array<string, int|bool|array{int, int, int}>>, list<array{int, int, int}>}> what
     *                                                                                                                      had been spent before, what happens in each year, and what
     *                                                                                                                      is pending at its end, what the grant owes besides and its result
     */
    public static function table(): iterable
    {
        // Kept 600, and 600 may be. Before, 100 were pending: 400 go out and the debt goes down 100
        yield 'cut, and all given back in one entry' => [900, [['cut' => 600, 'back' => 400]], [[0, 0, -300]]];
        yield 'cut, and all given back the year after' => [900, [['cut' => 600], ['back' => 400]], [[100, 300, -300], [0, 0, 0]]];
        yield 'cut, and given back in two years' => [900, [['cut' => 600, 'back' => 50], ['back' => 350]], [[50, 300, -300], [0, 0, 0]]];

        yield 'what was left, given back in two years' => [600, [['back' => 100], ['back' => 300]], [[300, 0, 0], [0, 0, 0]]];
        yield 'a part given back, and the rest spent the year after' => [600, [['back' => 100], ['out' => 300]], [[300, 0, 0], [0, 0, 0]]];
        yield 'a part spent, and the rest given back the year after' => [600, [['out' => 100], ['back' => 300]], [[300, 0, 0], [0, 0, 0]]];
        yield 'a part given back, and nobody wants the rest' => [600, [['back' => 100], ['giveUp' => true]], [[300, 0, 0], [0, 0, 300]]];
        yield 'a part given back, and nothing is left with it' => [600, [['back' => 300, 'whole' => true]], [[0, 0, 100]]];

        yield 'given back, and undone the year after' => [600, [['back' => 400], ['undo' => [0, 400, 400]]], [[0, 0, 0], [400, 0, 0]]];
        yield 'cut and given back, and undone the year after' => [900, [['cut' => 600, 'back' => 400], ['undo' => [0, 400, 400]]], [[0, 0, -300], [100, 300, 0]]];
        // 200 are given back in the end: the 100 that were left and 100 of the 300 that were cut
        yield 'cut and given back, and a half undone the year after' => [900, [['cut' => 600, 'back' => 400], ['undo' => [0, 200, 200]]], [[0, 0, -300], [0, 200, 0]]];
        yield 'and the other half after it' => [900, [['cut' => 600, 'back' => 400], ['undo' => [0, 200, 200]], ['undo' => [0, 200, 200]]], [[0, 0, -300], [0, 200, 0], [100, 300, 0]]];
        // The first of two undone once less was granted: 100 are owed, and what is pending again says them
        yield 'given back in two years, and the first undone' => [600, [['back' => 100], ['cut' => 500, 'back' => 400], ['undo' => [0, 100, 100]]], [[300, 0, 0], [0, 0, -100], [100, 0, 0]]];
        yield 'given back again after it was undone' => [600, [['back' => 100], ['cut' => 500, 'back' => 400], ['undo' => [0, 100, 100]], ['back' => 100]], [[300, 0, 0], [0, 0, -100], [100, 0, 0], [0, 0, 0]]];

        // What is paid besides is an expense like any other
        yield 'given back with interest' => [600, [['back' => 400, 'interest' => 20]], [[0, 0, -20]]];
        yield 'given back in two years, with interest' => [600, [['back' => 100, 'interest' => 20], ['back' => 300]], [[300, 0, -20], [0, 0, 0]]];
        yield 'given back with interest, and undone' => [600, [['back' => 400, 'interest' => 20], ['undo' => [0, 420, 400]]], [[0, 0, -20], [400, 0, 20]]];
        yield 'given back with interest, and only that undone' => [600, [['back' => 100, 'interest' => 20], ['undo' => [0, 20, 0]]], [[300, 0, -20], [300, 0, 20]]];

        yield 'given back, and another payment not spent' => [600, [['back' => 400], ['in' => 400]], [[0, 0, 0], [0, 400, 0]]];
        yield 'given back, and cut the year after' => [600, [['back' => 400], ['cut' => 500], ['loose' => 100]], [[0, 0, 0], [0, 100, -100], [0, 0, 0]]];
        // As the guide used to say: still right
        yield 'given back without saying it, and given up then' => [600, [['loose' => 400, 'giveUp' => true]], [[0, 0, 0]]];
    }

    /**
     * @param  list<array<string, int|bool|array{int, int, int}>>  $steps
     * @param  list<array{int, int, int}>  $told
     */
    #[DataProvider('table')]
    public function test_what_is_owed_and_what_each_year_loses(int $spent, array $steps, array $told): void
    {
        $this->assertSame($told, $this->happens($spent, $steps, areApproved: true));
    }

    /**
     * What the opening had to be paid because it was left of A, a grant of 1.000 € with 600 € or so spent, and
     * something else apart: what was left of B, another one with 1.000 € come in, or an invoice nobody has
     * paid yet. What is pending of the other thing says nothing of what A owes.
     *
     * Each year says what each does: `back` settling it, `loose` without, `cut`, `in`, `out` settling it, and `undo`, all
     * of it, of which `back` of its own.
     *
     * @return iterable<string, array{array{int, int}, array{int, int}|null, int, list<array<string, array<string, int>>>, list<array{int, int, int}>}> what
     *                                                                                                                                                  had come in and been spent of A and of B, what was pending, what
     *                                                                                                                                                  happens in each year, and what is pending at its end, what both
     *                                                                                                                                                  owe besides and its result
     */
    public static function shared(): iterable
    {
        // 500 € pending: 400 of A and 100 of B. A keeps 600 and 500 may be: it owes 100, and B its own
        yield 'A gives back its part, and is cut the year after' => [[1_000, 600], [1_000, 900], 500, [['A' => ['back' => 400]], ['A' => ['cut' => 500]], ['A' => ['loose' => 100]]], [[100, 0, 0], [100, 100, -100], [100, 0, 0]]];
        yield 'the same with an invoice in place of B' => [[1_000, 600], null, 500, [['A' => ['back' => 400]], ['A' => ['cut' => 500]]], [[100, 0, 0], [100, 100, -100]]];
        // 500 € go out at once, and only 400 were of what is pending
        yield 'A is cut and gives it all back at once' => [[1_000, 600], [1_000, 900], 500, [['A' => ['cut' => 500, 'back' => 500]]], [[100, 0, -100]]];
        yield 'A is cut, and gives it back in two years' => [[1_000, 600], [1_000, 900], 500, [['A' => ['cut' => 500, 'back' => 100]], ['A' => ['back' => 400]]], [[400, 100, -100], [100, 0, 0]]];
        // 400 € pending: 100 of A and 300 of B. A keeps 950 with 600 spent: 350, and B 300
        yield 'A gives back a half of its part, and 300 € come in that it has not spent' => [[700, 600], [1_000, 700], 400, [['A' => ['back' => 50, 'in' => 300]]], [[350, 300, 0]]];
        yield 'both give back their part' => [[1_000, 600], [1_000, 900], 500, [['A' => ['back' => 100]], ['B' => ['back' => 100]], ['A' => ['back' => 300]]], [[400, 0, 0], [300, 0, 0], [0, 0, 0]]];
        yield 'both give back, and A is cut then' => [[1_000, 600], [1_000, 900], 500, [['A' => ['back' => 400], 'B' => ['back' => 100]], ['A' => ['cut' => 500]]], [[0, 0, 0], [0, 100, -100]]];
        // What is spent of its part is not left to be given back: 200 € of A go out, 100 were pending
        yield 'A spends most of its part, and gives back the rest once cut' => [[1_000, 600], [1_000, 900], 500, [['A' => ['out' => 300]], ['A' => ['cut' => 800, 'back' => 200]]], [[200, 0, 0], [100, 0, -100]]];
        // 100 € of A are pending again, so of the 100 € it owes nothing is told besides; those of B are there too
        yield 'the first of two of A undone, with those of B still pending' => [[1_000, 600], [1_000, 900], 500, [['A' => ['back' => 100]], ['A' => ['cut' => 500, 'back' => 400]], ['A' => ['undo' => 0]]], [[400, 0, 0], [100, 0, -100], [200, 0, 0]]];
        yield 'and given back again' => [[1_000, 600], [1_000, 900], 500, [['A' => ['back' => 100]], ['A' => ['cut' => 500, 'back' => 400]], ['A' => ['undo' => 0]], ['A' => ['back' => 100]]], [[400, 0, 0], [100, 0, -100], [200, 0, 0], [100, 0, 0]]];
    }

    /**
     * @param  array{int, int}  $a
     * @param  array{int, int}|null  $b
     * @param  list<array<string, array<string, int>>>  $steps
     * @param  list<array{int, int, int}>  $told
     */
    #[DataProvider('shared')]
    public function test_what_is_pending_of_something_else_says_nothing_of_a_grant(array $a, ?array $b, int $pending, array $steps, array $told): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 500_000], [], [
            $this->pending(PendingDirection::Payable, 'A', ($a[0] - $a[1]) * 100),
            $this->pending(PendingDirection::Payable, 'B', ($pending - $a[0] + $a[1]) * 100),
        ]));
        $settles = ['A' => $this->pendingCalled('A'), 'B' => $this->pendingCalled('B')];
        $activity = $this->anActivity()->id;
        $data = fn (string $name, int $granted) => $this->grantData($activity, data: ['reference' => $name, 'granted' => Money::fromCents($granted * 100), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(($name === 'A' ? $a : $b ?? $a)[0] * 100), Money::fromCents(($name === 'A' ? $a : $b ?? $a)[1] * 100), [$settles[$name]])]);
        $grants = array_map(fn (string $name): Grant => app(GrantServiceInterface::class)->create($data($name, 1_000), null), $b === null ? ['A' => 'A'] : ['A' => 'A', 'B' => 'B']);
        /** @var array<string, list<Entry>> $back */
        $back = [];
        $actual = [];

        foreach ($steps as $number => $step) {
            if ($number > 0) {
                $this->approved($year);
                $this->travelTo((2026 + $number).'-06-15 10:00:00');
                $year = app(FiscalYearServiceInterface::class)->openNext(null);
            }

            foreach ($step as $name => $does) {
                $on = (2026 + $number).'-02-0';

                if (isset($does['cut'])) {
                    $this->editGrant($grants[$name]->id, $data($name, $does['cut']));
                }

                if (isset($does['in'])) {
                    $this->anEntry(EntryKind::Income, $does['in'] * 100, $on.'1', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grants[$name], GrantShareKind::Received, $does['in'] * 100)]);
                }

                if (isset($does['out'])) {
                    $this->anEntry(cents: $does['out'] * 100, on: $on.'2', activityId: $activity, grants: [$this->share($grants[$name], GrantShareKind::Spent, $does['out'] * 100)], settles: $settles[$name]);
                }

                foreach (['back' => $settles[$name], 'loose' => null] as $kind => $chosen) {
                    if (isset($does[$kind])) {
                        $back[$name][] = $this->givenBack($grants[$name], $does[$kind], $on.'3', $chosen, 0, false);
                    }
                }

                if (isset($does['undo'])) {
                    $undone = $back[$name][$does['undo']];
                    $this->undo($undone, $grants[$name], intdiv($undone->amount->cents, 100), intdiv($undone->amount->cents, 100), $on.'4');
                }
            }

            $actual[] = $this->told($year);
        }

        $this->assertSame($told, $actual);
    }

    /**
     * With every year open, the first ones know what came later, and it changes nothing
     */
    public function test_the_same_with_the_first_year_still_open(): void
    {
        $this->assertSame([[300, 0, 0], [0, 0, 0]], $this->happens(600, [['back' => 100], ['back' => 300]], areApproved: false));
    }

    public function test_undoing_it_is_neither_income_nor_an_expense(): void
    {
        $this->happens(600, [['back' => 400], ['undo' => [0, 400, 400]]], areApproved: true);

        $this->assertSame([], $this->categories($this->accounts($this->years[1])));
    }

    public function test_what_is_given_back_is_only_an_expense_past_what_was_pending(): void
    {
        $this->happens(900, [['cut' => 600, 'back' => 400], ['undo' => [0, 400, 400]]], areApproved: true);

        $this->assertSame(['Reintegro de subvenciones' => 300], $this->categories($this->accounts($this->years[0])));
        $this->assertSame([], $this->categories($this->accounts($this->years[1])));
    }

    /**
     * Undone, each part goes from where it was paid: nothing is left in an activity nor taken from another
     */
    public function test_undone_in_several_activities_none_of_them_gains_nor_loses(): void
    {
        [$grant, $settles, $year] = $this->aGrantLeftWith(400);
        $entries = array_map(fn (string $name, int $euros): Entry => $this->anEntry(
            cents: $euros * 100, on: '2026-02-01', categoryId: $this->usual('Reintegro de subvenciones'), activityId: $this->anActivity($name)->id,
            grants: [$this->share($grant, GrantShareKind::Repaid, $euros * 100)], settles: $settles,
        ), ['Torneo', 'Biblioteca'], [100, 300]);
        $this->approved($year);
        $this->travelTo('2027-06-15 10:00:00');
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        array_map(fn (Entry $entry, int $euros) => $this->undo($entry, $grant, $euros, $euros, '2027-02-01'), $entries, [100, 300]);

        $this->assertSame([400, 0, 0], $this->told($next));
        $accounts = $this->accounts($next);
        $this->assertSame([], $this->categories($accounts));
        $this->assertSame([0, 0], array_values(array_map(static fn (ActivityOutcome $activity): int => $activity->outcome->inYear(CategoryType::Expense)->cents, array_filter($accounts->activities, static fn (ActivityOutcome $activity): bool => in_array($activity->name, ['Torneo', 'Biblioteca'], true)))));
    }

    /**
     * 1.000 € of a grant with 600 € spent: 100 € given back, 400 € more once 500 € were granted, and the
     * first ones undone. Those are pending again, so closing it lets nothing go. 50 € come in after that,
     * and closed again, those are
     */
    public function test_what_an_approved_year_had_pending_again_was_not_let_go_then(): void
    {
        $this->happens(600, [['back' => 100], ['cut' => 500, 'back' => 400], ['undo' => [0, 100, 100]]], areApproved: true);
        $grant = app(GrantRepositoryInterface::class)->find((string) TreasuryGrantModel::query()->sole()->id);
        $this->assertInstanceOf(Grant::class, $grant);
        $data = fn (GrantStatus $status) => $this->grantData($grant->activityId, $status, ['granted' => Money::fromCents(50_000), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => $grant->before]);
        $this->closeGrant($grant->id, $data(GrantStatus::Closed));
        $this->assertSame(0, $this->accounts($this->years[2])->grants[0]->remainder?->letGo->cents);
        $this->approved($this->years[2]);
        $this->travelTo('2029-06-15 10:00:00');
        $year = app(FiscalYearServiceInterface::class)->openNext(null);

        $this->editGrant($grant->id, $data(GrantStatus::Granted));
        $this->anEntry(EntryKind::Income, 5_000, '2029-02-01', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 5_000)]);
        $this->closeGrant($grant->id, $data(GrantStatus::Closed));

        $this->assertSame([100, 0, 50], $this->told($year));
        $this->assertSame(5_000, $this->accounts($year)->grants[0]->remainder?->letGoInYear->cents);
        $this->assertTrue($this->accounts($year)->grants[0]->leavesMoneyInYear());
    }

    public function test_the_grant_says_that_it_was_given_back(): void
    {
        $this->happens(900, [['cut' => 600, 'back' => 400]], areApproved: true);

        $grant = $this->accounts($this->years[0])->grants[0];
        $this->assertSame([40_000, 0], [$grant->repaid->cents, $grant->position->cents]);
    }

    /** @var list<FiscalYear> */
    private array $years = [];

    /**
     * A grant of 1.000 €, come in before the first year, with some left that the opening has to be paid
     *
     * @return array{Grant, string, FiscalYear}
     */
    private function aGrantLeftWith(int $euros, int $others = 0): array
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [
            $this->pending(PendingDirection::Payable, 'Sin gastar', $euros * 100),
            ...$others === 0 ? [] : [$this->pending(PendingDirection::Payable, 'Factura', $others * 100)],
        ]));
        $pending = $this->pendingCalled('Sin gastar');
        $grant = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, data: ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents((1_000 - $euros) * 100), [$pending])]), null);

        return [$grant, $pending, $year];
    }

    /**
     * @param  list<array<string, int|bool|array{int, int, int}>>  $steps
     * @return list<array{int, int, int}>
     */
    private function happens(int $spent, array $steps, bool $areApproved): array
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [$this->pending(PendingDirection::Payable, 'Sin gastar', (1_000 - $spent) * 100)]));
        $pending = $this->pendingCalled('Sin gastar');
        $activity = $this->anActivity()->id;
        $data = fn (int $granted) => $this->grantData($activity, data: ['granted' => Money::fromCents($granted * 100), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents($spent * 100), [$pending])]);
        $grant = app(GrantServiceInterface::class)->create($data(1_000), null);
        /** @var list<Entry> $back */
        $back = [];
        $told = [];

        foreach ($steps as $number => $step) {
            if ($number > 0) {
                if ($areApproved) {
                    $this->approved($year);
                }

                $this->travelTo((2026 + $number).'-06-15 10:00:00');
                $year = app(FiscalYearServiceInterface::class)->openNext(null);
            }

            $this->years[] = $year;
            $on = (2026 + $number).'-02-0';

            if (is_int($step['cut'] ?? null)) {
                $this->editGrant($grant->id, $data($step['cut']));
            }

            if (is_int($step['in'] ?? null)) {
                $this->anEntry(EntryKind::Income, $step['in'] * 100, $on.'1', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, $step['in'] * 100)]);
            }

            if (is_int($step['out'] ?? null)) {
                $this->anEntry(cents: $step['out'] * 100, on: $on.'2', activityId: $activity, grants: [$this->share($grant, GrantShareKind::Spent, $step['out'] * 100)], settles: $pending);
            }

            foreach (['back' => $pending, 'loose' => null] as $kind => $settles) {
                if (is_int($step[$kind] ?? null)) {
                    $interest = is_int($step['interest'] ?? null) ? $step['interest'] : 0;
                    $back[] = $this->givenBack($grant, $step[$kind], $on.'3', $settles, $interest, ($step['whole'] ?? false) === true);
                }
            }

            if (is_array($step['undo'] ?? null)) {
                [$which, $amount, $ofGrant] = $step['undo'];
                $this->undo($back[$which], $grant, $amount, $ofGrant, $on.'4');
            }

            if (($step['giveUp'] ?? false) === true) {
                $this->writeOff($pending, $year, 'Otros ingresos', 'No hay que devolverlo');
            }

            $told[] = $this->told($year);
        }

        return $areApproved ? $told : array_map($this->told(...), $this->years);
    }

    private function givenBack(Grant $grant, int $euros, string $on, ?string $settles, int $interest, bool $isWhole): Entry
    {
        return $this->anEntry(
            cents: ($euros + $interest) * 100, on: $on, categoryId: $this->usual('Reintegro de subvenciones'),
            grants: [$this->share($grant, GrantShareKind::Repaid, $euros * 100)], settles: $settles, whole: $isWhole,
        );
    }

    private function cut(Grant $grant, int $euros): void
    {
        $this->editGrant($grant->id, $this->grantData($grant->activityId, data: ['granted' => Money::fromCents($euros * 100), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => app(GrantRepositoryInterface::class)->find($grant->id)->before ?? new GrantBefore]));
    }

    private function saveAgain(Entry $entry, Grant $grant, int $euros, string $settles): void
    {
        $this->editEntry($entry->id, $this->entryData(cents: $euros * 100, on: $entry->occurredOn->format('Y-m-d'), categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, $euros * 100)], settles: $settles));
    }

    private function undo(Entry $entry, Grant $grant, int $euros, int $ofGrant, string $on): void
    {
        $shares = new GrantShareList($ofGrant === 0 ? [] : [new GrantShare($grant->id, GrantShareKind::Repaid, Money::fromCents($ofGrant * 100))]);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable($on), Money::fromCents($euros * 100), 'Contraasiento', 'El banco la ha rechazado', $shares));
    }

    private function accounts(FiscalYear $year): AnnualAccounts
    {
        return app(ClosingServiceInterface::class)->show($year->id)->accounts;
    }

    /**
     * 500 € are pending, and 400 € of them are of the grant. It gives back 100 € in 2026, which are undone
     * in 2027, when it gives back 400 € after all and is cut to 500 €
     */
    public function test_giving_back_again_what_was_undone_never_settles_more_than_was_left(): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400, others: 100);
        $first = $this->givenBack($grant, 100, '2026-02-01', $pending, 0, false);
        $this->approved($year);
        $this->travelTo('2027-06-15 10:00:00');
        $year = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->undo($first, $grant, 100, 100, '2027-02-01');
        $undone = TreasuryEntryModel::query()->where('reverses_entry_id', $first->id)->sole()->id;
        $second = $this->givenBack($grant, 400, '2027-02-02', $pending, 0, false);
        $this->cut($grant, 500);

        $shares = fn (int $euros): array => [$this->share($grant, GrantShareKind::Repaid, $euros * 100)];
        $less = fn (int $euros): Closure => fn () => $this->editEntry($undone, $this->entryData(cents: $euros * 100, on: '2027-02-01', notes: 'Error', grants: $shares($euros)));

        foreach ([fn () => $this->deleteEntry($undone), $less(50)] as $change) {
            try {
                $change();
                $this->fail('It settled more than there was');
            } catch (EntryRefusedException $refused) {
                $this->assertSame(EntryRefusal::PendingSettled, $refused->reason);
            }
        }

        // What does not undo less is nobody's business
        $this->editEntry($undone, $this->entryData(cents: 10_000, on: '2027-02-03', notes: 'Otro motivo', grants: $shares(100)));

        // As it is told: without what is pending in the other one, and then with it again
        $repaid = fn (?string $settles) => $this->editEntry($second->id, $this->entryData(cents: 40_000, on: '2027-02-02', categoryId: $this->usual('Reintegro de subvenciones'), grants: $shares(400), settles: $settles));
        $repaid(null);
        $this->deleteEntry($undone);
        $repaid($pending);

        $this->assertSame([100, 0, -100], $this->told($year));
    }

    /**
     * 500 € are pending, and 400 € of them are of the grant: 300 € are given back in 2026. In 2027 it is cut to
     * 500 €, 200 € more are given back and the 300 € are undone. What it settles now is what counts, whenever
     * each entry was saved
     *
     * @return iterable<string, array{list<array{string, int}>, array{int, int, int}}> what is done then with each one given back in 2027, and
     *                                                                                 what is pending, what the grant owes besides and the result
     */
    public static function savedAgain(): iterable
    {
        yield 'as it was' => [[], [400, 0, -100]];
        // It settles 200 € now, not 100 €: 200 € of it and 100 € of the rest are pending, of the 400 € that are owed
        yield 'saved again' => [[['save', 200]], [300, 100, -100]];
        yield 'saved again twice' => [[['save', 200], ['save', 200]], [300, 100, -100]];
        yield 'less, and then as it was' => [[['save', 50], ['save', 200]], [300, 100, -100]];
        yield 'deleted' => [[['delete', 0]], [500, 100, -100]];
    }

    /**
     * @param  list<array{string, int}>  $then
     * @param  array{int, int, int}  $told
     */
    #[DataProvider('savedAgain')]
    public function test_it_owes_the_same_whenever_each_entry_was_saved(array $then, array $told): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400, others: 100);
        $first = $this->givenBack($grant, 300, '2026-02-01', $pending, 0, false);
        $this->approved($year);
        $this->travelTo('2027-06-15 10:00:00');
        $year = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->cut($grant, 500);
        $second = $this->givenBack($grant, 200, '2027-02-01', $pending, 0, false);
        $this->undo($first, $grant, 300, 300, '2027-02-02');

        foreach ($then as [$does, $euros]) {
            $does === 'delete' ? $this->deleteEntry($second->id) : $this->saveAgain($second, $grant, $euros, $pending);
        }

        $this->assertSame($told, $this->told($year));
    }

    /**
     * 400 € were left, it is cut to 500 € and gives back 100 € and 400 € the same year. Nobody saves the second again
     */
    public function test_changing_one_of_two_in_the_same_year_changes_what_is_owed_only_by_that(): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400);
        $this->cut($grant, 500);
        $first = $this->givenBack($grant, 100, '2026-02-01', $pending, 0, false);
        $this->givenBack($grant, 400, '2026-02-02', $pending, 0, false);
        $this->assertSame([0, 0, -100], $this->told($year));

        $this->saveAgain($first, $grant, 50, $pending);
        $this->assertSame([50, 0, -100], $this->told($year));

        $this->deleteEntry($first->id);
        $this->assertSame([100, 0, -100], $this->told($year));
    }

    /**
     * All that was left is given back and 50 € are spent besides. With 50 € less given back, those paid for them:
     * until the expense says that it settles what is pending, it is still there to be seen
     */
    public function test_what_is_spent_of_what_was_left_is_pending_until_it_is_said(): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400);
        $back = $this->givenBack($grant, 400, '2026-02-01', $pending, 0, false);
        $spent = $this->anEntry(cents: 5_000, on: '2026-02-02', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 5_000)]);
        $this->saveAgain($back, $grant, 350, $pending);

        $this->assertSame([50, 0, -50], $this->told($year));

        $this->editEntry($spent->id, $this->entryData(cents: 5_000, on: '2026-02-02', categoryId: $spent->categoryId, activityId: $grant->activityId, grants: $spent->grants->shares, settles: $pending));
        $this->assertSame([0, 0, 0], $this->told($year));
    }

    /**
     * It paid 100 € of what was left, which are undone, and all of it is given back then
     */
    public function test_nor_does_paying_again_what_was_undone(): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400, others: 100);
        $spent = [$this->share($grant, GrantShareKind::Spent, 10_000)];
        $paid = $this->anEntry(cents: 10_000, on: '2026-02-01', grants: $spent, settles: $pending);
        $this->approved($year);
        $this->travelTo('2027-06-15 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $undone = $this->reverse($paid->id, new ReversalDataDTO(new DateTimeImmutable('2027-02-01'), Money::fromCents(10_000), 'Contraasiento', 'Error', new GrantShareList($spent)));
        $second = $this->givenBack($grant, 400, '2027-02-02', $pending, 0, false);

        try {
            $this->deleteEntry($undone->id);
            $this->fail('It settled more than there was');
        } catch (EntryRefusedException $refused) {
            $this->assertSame(EntryRefusal::PendingSettled, $refused->reason);
        }

        $this->deleteEntry($second->id);
        $this->deleteEntry($undone->id);
        $this->assertSame(30_000, $this->leftOf($pending));
    }

    /**
     * A bill of the opening that a grant pays is no money left of it, so it is settled whole
     */
    public function test_a_bill_undone_and_paid_after_all_is_settled_again(): void
    {
        [$grant, , $year] = $this->aGrantLeftWith(100, others: 300);
        $bill = $this->pendingCalled('Factura');
        $spent = [$this->share($grant, GrantShareKind::Spent, 30_000)];
        $paid = $this->anEntry(cents: 30_000, on: '2026-02-01', grants: $spent, settles: $bill);
        $this->approved($year);
        $this->travelTo('2027-06-15 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $undone = $this->reverse($paid->id, new ReversalDataDTO(new DateTimeImmutable('2027-02-01'), Money::fromCents(30_000), 'Contraasiento', 'Error', new GrantShareList($spent)));
        $this->assertSame(30_000, $this->leftOf($bill));

        $this->deleteEntry($undone->id);

        $this->assertSame(0, $this->leftOf($bill));
    }

    /**
     * What was left of one is given up, and all that was settled of the other is not: each euro is still of
     * whom it was, though the entry that gave it back is not there any more
     */
    public function test_giving_up_what_was_left_of_one_grant_takes_nothing_of_another(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [$this->pending(PendingDirection::Payable, 'A', 40_000), $this->pending(PendingDirection::Payable, 'B', 10_000)]));
        $grants = array_map(fn (string $name, int $left): Grant => app(GrantServiceInterface::class)->create($this->grantData($this->anActivity($name)->id, data: ['reference' => $name, 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents(100_000 - $left), [$this->pendingCalled($name)])]), null), ['A', 'B'], [40_000, 10_000]);
        $back = $this->givenBack($grants[1], 100, '2026-02-01', $this->pendingCalled('B'), 0, false);
        $this->writeOff($this->pendingCalled('A'), $year, 'Otros ingresos', 'No hay que devolverlo');
        $this->deleteEntry($back->id);
        $this->assertSame([100, 0, 400], $this->told($year));

        try {
            $this->givenBack($grants[0], 100, '2026-02-02', $this->pendingCalled('A'), 0, false);
            $this->fail('It settled what is of another');
        } catch (EntryRefusedException $refused) {
            $this->assertSame(EntryRefusal::PendingSettled, $refused->reason);
        }

        // Given back all the same, it costs, and what is owed of the other is still there
        $this->givenBack($grants[0], 100, '2026-02-02', null, 0, false);
        $this->assertSame([100, 0, 300], $this->told($year));
    }

    /**
     * 500 € are spent on a grant that had 400 € left, with 100 € of something else pending
     */
    public function test_an_expense_settles_no_more_than_was_left_of_its_grant(): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400, others: 100);

        $this->anEntry(cents: 50_000, on: '2026-02-01', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 50_000)], settles: $pending);

        $this->assertSame([100, 0, -100], $this->told($year));
    }

    /**
     * An invoice of 300 € paid with two grants, and only what one of them pays was left of it
     */
    public function test_an_entry_of_several_grants_settles_only_what_is_of_the_one_it_was_left_of(): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400);
        $other = $this->aGrant();

        $this->anEntry(cents: 30_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 10_000), $this->share($other, GrantShareKind::Spent, 20_000)], settles: $pending);

        // 200 € are still to come of the other one
        $this->assertSame([300, -200, 0], $this->told($year));
    }

    /**
     * 500 € are pending, 400 € of A and 100 € of B, and nobody said it before the first year was approved: they
     * cannot be split any more. What is spent chooses it as always, and what is given back does without its grant
     */
    public function test_what_can_be_done_once_two_grants_in_one_cannot_be_split(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [$this->pending(PendingDirection::Payable, 'Las dos', 50_000)]));
        $grants = array_map(fn (string $name, int $spent): Grant => app(GrantServiceInterface::class)->create($this->grantData($this->anActivity($name)->id, data: ['reference' => $name, 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents($spent))]), null), ['A', 'B'], [60_000, 90_000]);
        $this->approved($year);
        $this->travelTo('2027-06-15 10:00:00');
        $year = app(FiscalYearServiceInterface::class)->openNext(null);
        $both = $this->pendingCalled('Las dos');
        $back = fn (int $euros): Entry => $this->anEntry(cents: $euros * 100, on: '2027-02-02', categoryId: $this->usual('Reintegro de subvenciones'), settles: $both);

        $this->anEntry(cents: 30_000, on: '2027-02-01', activityId: $grants[0]->activityId, grants: [$this->share($grants[0], GrantShareKind::Spent, 30_000)], settles: $both);
        $this->assertSame([200, 0, 0], $this->told($year));

        $back(100);
        $this->assertSame([100, 0, 0], $this->told($year));

        $back(100);
        $this->assertSame([0, 0, 0], $this->told($year));
    }

    /**
     * 600 € had come in, 400 € were to come and 500 € were spent. Those 400 € never come: what there really was is
     * given back first, and the rest is nobody's
     */
    public function test_what_was_to_come_and_never_does_is_given_up_after_giving_back_what_there_was(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [$this->pending(PendingDirection::Receivable, 'Segundo pago', 40_000), $this->pending(PendingDirection::Payable, 'Sin gastar', 50_000)]));
        [$toCome, $left] = [$this->pendingCalled('Segundo pago'), $this->pendingCalled('Sin gastar')];
        $grant = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, data: ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(60_000), Money::fromCents(50_000), [$toCome, $left])]), null);

        $this->givenBack($grant, 100, '2026-02-01', $left, 0, false);
        $this->writeOff($toCome, $year);
        $this->writeOff($left, $year, 'Otros ingresos', 'No llegó');

        $this->assertSame([0, 0, 0], $this->told($year));
    }

    /**
     * 1.000 € came in and 600 € were spent, with a bill of 300 € still to be paid with it: 100 € were left
     */
    public function test_a_bill_the_grant_was_to_pay_was_spent_before(): void
    {
        [, , $year] = $this->aGrantLeftWith(100, others: 300);

        $this->anEntry(cents: 30_000, on: '2026-02-01', settles: $this->pendingCalled('Factura'));

        $this->assertSame([100, 0, 0], $this->told($year));
    }

    /**
     * 100 € of what was left are spent, and 100 € more are given back without saying that they were of it. Undoing
     * both, only what was given back could be told as less given back, and it had not settled anything
     */
    public function test_undoing_what_was_spent_of_what_was_left_says_nothing_of_what_was_given_back(): void
    {
        [$grant, $pending, $year] = $this->aGrantLeftWith(400);
        $spent = $this->anEntry(cents: 10_000, on: '2026-02-01', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 10_000)], settles: $pending);
        $back = $this->givenBack($grant, 100, '2026-02-02', null, 0, false);
        $this->approved($year);
        $this->travelTo('2027-06-15 10:00:00');
        $year = app(FiscalYearServiceInterface::class)->openNext(null);

        foreach ([$spent, $back] as $entry) {
            $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-02-01'), Money::fromCents(10_000), 'Contraasiento', 'Error'));
        }

        $this->assertSame([400, 0, 100], $this->told($year));
        $this->assertSame(['Subvenciones de la actividad' => 100], $this->categories($this->accounts($year)));
    }

    /**
     * 600 € had come in, 400 € more were to come and 700 € were spent: 300 € of it would have to be given back
     */
    public function test_what_was_still_to_come_may_be_what_was_left(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [$this->pending(PendingDirection::Receivable, 'Segundo pago', 40_000), $this->pending(PendingDirection::Payable, 'Sin gastar', 30_000)]));
        [$toCome, $left] = [$this->pendingCalled('Segundo pago'), $this->pendingCalled('Sin gastar')];
        $grant = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, data: ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(60_000), Money::fromCents(70_000), [$toCome, $left])]), null);
        $this->assertSame([300, 0, 0], $this->told($year));

        $this->anEntry(EntryKind::Income, 40_000, '2026-02-01', categoryId: $this->usual('Subvenciones de la actividad'), settles: $toCome);
        $this->assertSame([300, 0, 0], $this->told($year));

        $this->givenBack($grant, 100, '2026-02-02', $left, 0, false);
        $this->anEntry(cents: 20_000, on: '2026-02-03', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 20_000)], settles: $left);
        $this->assertSame([0, 0, 0], $this->told($year));
    }

    /**
     * @return array{int, int, int} in euros: what is still pending, what the grant owes besides (to be collected, below zero) and the result
     */
    private function told(FiscalYear $year): array
    {
        $balance = $this->accounts($year)->balance;
        $sum = static fn (BalanceSection $section): int => array_sum(array_map(static fn (BalanceItem $item): int => $item->amount->cents, $balance->of($section)));
        $this->assertSame(0, $balance->gap()->cents);

        return [intdiv($sum(BalanceSection::Payables), 100), intdiv($sum(BalanceSection::GrantsUnspent) - $sum(BalanceSection::GrantsReceivable), 100), intdiv($balance->surplus->cents, 100)];
    }

    /**
     * @return array<string, int> in euros, those that count something
     */
    private function categories(AnnualAccounts $accounts): array
    {
        $euros = [];

        foreach ($accounts->result->categories as $category) {
            if ($category->total()->cents !== 0) {
                $euros[$category->name] = intdiv($category->total()->cents, 100);
            }
        }

        return $euros;
    }
}
