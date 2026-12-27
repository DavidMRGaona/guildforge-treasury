<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Money of a grant that was left when the first year opened, said there as something to be paid, and
 * given back since by entries that settle it. A grant of 1.000 €, all of it come in before.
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

    public function test_the_grant_says_that_it_was_given_back(): void
    {
        $this->happens(900, [['cut' => 600, 'back' => 400]], areApproved: true);

        $grant = $this->accounts($this->years[0])->grants[0];
        $this->assertSame([40_000, 0], [$grant->repaid->cents, $grant->position->cents]);
    }

    /** @var list<FiscalYear> */
    private array $years = [];

    /**
     * @param  list<array<string, int|bool|array{int, int, int}>>  $steps
     * @return list<array{int, int, int}>
     */
    private function happens(int $spent, array $steps, bool $areApproved): array
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], [$this->pending(PendingDirection::Payable, 'Sin gastar', (1_000 - $spent) * 100)]));
        $pending = TreasuryPendingModel::query()->sole()->id;
        $activity = $this->anActivity()->id;
        $data = fn (int $granted) => $this->grantData($activity, data: ['granted' => Money::fromCents($granted * 100), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents($spent * 100))]);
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
