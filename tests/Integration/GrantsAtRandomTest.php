<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Support\SettleFields;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\OpeningOnPaper;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What is done with money of grants that was left when the first year opened, in any order and always the
 * same one for each seed, and what the accounts say after each step against what is worked out on paper.
 * When it fails it says every step, in euros.
 *
 * @phpstan-import-type Movement from OpeningOnPaper
 */
final class GrantsAtRandomTest extends ModuleTestCase
{
    use CreatesTreasury;

    private const int STEPS = 45;

    private const int LAST = 2029;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Randomizer $random;

    private OpeningOnPaper $paper;

    /** @var array<int, FiscalYear> those still open, one or two */
    private array $open = [];

    /** @var array<string, string> what the opening had to be paid, by grant, and the bill */
    private array $pendings = [];

    private string $activity;

    /** @var array<string, Grant> */
    private array $grants = [];

    /** @var array<string, array{string, int, int}> of which grant, in which year and how much was given up */
    private array $writeOffs = [];

    /** @var list<string> */
    private array $told = [];

    /** @var array<int, int> what there was once what is owed is taken out, when each year ended */
    private array $worth = [];

    /**
     * @return iterable<string, array{int}>
     */
    public static function seeds(): iterable
    {
        foreach (range(1, 16) as $seed) {
            yield 'seed '.$seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function test_the_accounts_say_what_is_owed_whatever_is_done(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $this->opens();
        $this->compares();

        for ($step = 0; $step < self::STEPS; $step++) {
            $done = null;

            // One that has nothing to be done with is another one
            while ($done === null) {
                $done = $this->does($this->pick(['A', 'B']), $this->pick([$this->firstOpen(), $this->lastOpen()]));
            }

            $this->told[] = $done;
            $this->compares();
        }
    }

    private function opens(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->paper = new OpeningOnPaper(bill: 5_000 * $this->random->getInt(1, 4), cash: 1_000_000);
        $this->paper->opens('A', 100_000, 100_000 - 5_000 * $this->random->getInt(4, 10), 100_000);
        $this->paper->opens('B', 80_000, 80_000 - 5_000 * $this->random->getInt(2, 6), 100_000);
        $left = [...array_map(static fn (array $grant): int => $grant['before'] - $grant['spent'], $this->paper->grants), 'bill' => $this->paper->bill];

        $this->open[2026] = $this->firstYear(opening: $this->opening([$this->anAccount()->id => $this->paper->cash], [], array_map(fn (string $name, int $cents): Pending => $this->pending(PendingDirection::Payable, $name, $cents), array_keys($left), $left)));
        $this->pendings = array_combine(array_keys($left), array_map($this->pendingCalled(...), array_keys($left)));
        $this->activity = $this->anActivity()->id;

        foreach (array_keys($this->paper->grants) as $name) {
            $this->grants[$name] = app(GrantServiceInterface::class)->create($this->data($name), null);
        }

        $this->told[] = 'opened with '.json_encode($left);
        $this->worth[2025] = $this->paper->cash - array_sum($left);
    }

    /**
     * @return string|null what was done; null when there is nothing to do it with
     */
    private function does(string $name, int $year): ?string
    {
        // Small ones most of the times, or nothing would be left after the first one
        $cents = 5_000 * $this->random->getInt(1, $this->pick([2, 2, 8]));
        $own = $this->ofYear($year, $name);
        $what = $this->pick(['repaid', 'repaid', 'repaid', 'spent', 'spent', 'spent', 'received', 'bill', 'change', 'change', 'save', 'save', 'link', 'share', 'share', 'share', 'delete', 'undo', 'undo', 'undo', 'undo less', 'undo no more', 'give up', 'wait for it again', 'cut', 'close', 'close the year', 'next', 'next']);

        return match ($what) {
            'repaid', 'spent', 'received' => $this->enters($name, $year, $what, $cents),
            'bill' => $this->paysTheBill($name, $year),
            'change' => $own === [] ? null : $this->saves($this->pick($own), $cents),
            'save' => $own === [] ? null : $this->saves($this->pick($own), null),
            'link' => $this->links($name, $year),
            'share' => $this->sharesTheRest($name, $year),
            'delete' => $own === [] ? null : $this->deletes($this->pick($own)),
            'undo' => $this->undoes($name, $this->firstOpen(), $cents),
            'undo less', 'undo no more' => $this->undoesLess($year, $what === 'undo less'),
            'give up' => $this->random->getInt(0, 2) === 0 ? $this->givesUp($name, $year) : null,
            'wait for it again' => $this->waitsForItAgain(),
            'cut' => $this->cuts($name),
            'close' => $this->random->getInt(0, 2) === 0 ? $this->closes($name) : null,
            'close the year' => $this->closesTheYear(),
            default => $this->goesOn(),
        };
    }

    /**
     * An entry of a grant, maybe with something else in it: interest, or a part of the other one
     */
    private function enters(string $name, int $year, string $kind, int $cents): ?string
    {
        if ($kind === 'received') {
            return $this->writes(null, ['year' => $year, 'isIncome' => true, 'amount' => $cents, 'shares' => [$name => ['kind' => $kind, 'amount' => $cents]], 'settles' => null, 'isWhole' => false]);
        }

        $shares = [$name => ['kind' => $kind, 'amount' => $cents]];

        if ($this->random->getInt(0, 4) === 0) {
            $shares[$name === 'A' ? 'B' : 'A'] = ['kind' => $this->pick(['spent', 'repaid']), 'amount' => 5_000 * $this->random->getInt(1, 3)];
        }

        $others = $this->random->getInt(0, 2) === 0 ? 2_000 : 0;
        // Most of the times it says that it was what was left, while something is
        $settles = $this->random->getInt(0, 7) < ($this->leftOf($this->pendings[$name]) > 0 ? 7 : 1) ? $name : null;

        return $this->writes(null, ['year' => $year, 'isIncome' => false, 'amount' => array_sum(array_column($shares, 'amount')) + $others, 'shares' => $shares, 'settles' => $settles, 'isWhole' => $settles !== null && $this->random->getInt(0, 6) === 0]);
    }

    /**
     * With nobody's money, or with that of a grant
     */
    private function paysTheBill(string $name, int $year): ?string
    {
        $cents = $this->leftOf($this->pendings['bill']);
        $shares = $this->random->getInt(0, 2) === 0 ? [$name => ['kind' => 'spent', 'amount' => $cents]] : [];

        return $cents === 0 ? null : $this->writes(null, ['year' => $year, 'isIncome' => false, 'amount' => $cents, 'shares' => $shares, 'settles' => 'bill', 'isWhole' => false]);
    }

    /**
     * As its form is filled, with another concept and maybe more or less of its first grant, or saying otherwise
     * whether it settles something
     */
    private function saves(string $id, ?int $cents): ?string
    {
        $movement = $this->paper->movements[$id];
        $name = array_key_first($movement['shares']);
        // Its form says that nothing was to be left only when somebody said so and it settles more than it is
        $movement['isWhole'] = SettleFields::fill($this->stored($id))[SettleFields::WHOLE] === true;
        $this->assertSame($this->paper->movements[$id]['isWhole'] && $movement['settled'] > ($movement['shares'][(string) $movement['settles']]['amount'] ?? $movement['amount']), $movement['isWhole'], implode("\n", $this->told));

        if ($cents !== null && $name !== null) {
            $movement['amount'] += $cents - $movement['shares'][$name]['amount'];
            $movement['shares'][$name] = [...$movement['shares'][$name], 'amount' => $cents];
        }

        if (! $movement['isIncome'] && $name !== null && $movement['settles'] !== 'bill' && $this->random->getInt(0, 4) === 0) {
            $movement = [...$movement, 'settles' => $movement['settles'] === null ? $name : null, 'isWhole' => false];
        }

        return $this->writes($id, $movement);
    }

    /**
     * Creates an entry, or changes one. It is refused only when nothing is left of what it says that it settles
     *
     * @param  array{year: int, isIncome: bool, amount: int, shares: array<string, array{kind: string, amount: int}>, settles: string|null, isWhole: bool, ...}  $movement
     */
    private function writes(?string $id, array $movement): ?string
    {
        $was = $id === null ? null : $this->paper->movements[$id];
        $after = [...$movement, 'settled' => 0, 'undone' => []];

        if (! $this->isPossible($id ?? 'new', $after)) {
            return null;
        }

        $settles = $movement['settles'] === null ? null : $this->pendings[$movement['settles']];
        $left = $settles === null ? 0 : $this->leftOf($settles) + ($was !== null && $was['settles'] === $movement['settles'] ? $was['settled'] : 0);
        $data = $this->entryData(
            $movement['isIncome'] ? EntryKind::Income : EntryKind::Expense, $movement['amount'], $movement['year'].'-02-01', categoryId: $this->categoryOf($movement['shares']), concept: 'Paso '.count($this->told),
            grants: array_map(fn (string $name, array $share): GrantShare => $this->share($this->grants[$name], GrantShareKind::from($share['kind']), $share['amount']), array_keys($movement['shares']), $movement['shares']),
            settles: $settles, whole: $movement['isWhole'],
        );
        $entry = null;
        $refused = $this->tries(function () use ($id, $data, &$entry): void {
            $entry = $id === null ? app(EntryServiceInterface::class)->create($data, new VoucherList, null) : $this->editEntry($id, $data);
        });
        $said = $movement['year'].' '.($was === null ? 'enters ' : 'saves '.$this->inWords($was).' as ').$this->inWords($after).($movement['isWhole'] ? ', and nothing is left' : '');
        $this->assertSame($settles !== null && $left <= 0 ? EntryRefusal::PendingSettled : null, $refused, implode("\n", [...$this->told, $said]));

        if ($entry instanceof Entry) {
            $this->paper->movements[$entry->id] = [...$after, 'settled' => $entry->settles->amount->cents ?? 0];
        }

        return $said.($refused instanceof EntryRefusal ? ': refused' : '');
    }

    /**
     * From what is pending, those that are of its grant and settle nothing yet
     */
    private function links(string $name, int $year): ?string
    {
        $ids = array_values(array_filter($this->ofYear($year, $name), fn (string $id): bool => ! $this->paper->movements[$id]['isIncome'] && $this->paper->movements[$id]['settles'] === null));

        if ($ids === []) {
            return null;
        }

        $refused = $this->tries(fn () => app(EntryServiceInterface::class)->settlePending($this->pendings[$name], $this->amountsOf($ids), null));

        if (! $refused instanceof EntryRefusal) {
            foreach ($ids as $id) {
                $this->paper->movements[$id] = [...$this->paper->movements[$id], 'settles' => $name, 'settled' => $this->stored($id)->settles->amount->cents ?? 0];
            }
        }

        return "$year $name links ".count($ids).($refused instanceof EntryRefusal ? ': refused' : '');
    }

    /**
     * From the ledger, what is of no grant of an entry is spent on one
     */
    private function sharesTheRest(string $name, int $year): ?string
    {
        $rest = fn (string $id): int => $this->paper->movements[$id]['amount'] - array_sum(array_column($this->paper->movements[$id]['shares'], 'amount'));
        $ids = array_values(array_filter($this->ofYear($year), fn (string $id): bool => ! $this->paper->movements[$id]['isIncome'] && $rest($id) > 0 && ($this->paper->movements[$id]['shares'][$name]['kind'] ?? 'spent') === 'spent'));

        if ($ids === [] || $this->paper->grants[$name]['isClosed']) {
            return null;
        }

        $id = $this->pick($ids);
        $movement = $this->paper->movements[$id];
        $cents = $rest($id);
        app(EntryServiceInterface::class)->spendOnGrant($this->grants[$name]->id, [$id => Money::fromCents($cents)], null);
        $movement['shares'][$name] = ['kind' => 'spent', 'amount' => ($movement['shares'][$name]['amount'] ?? 0) + $cents];
        $this->paper->movements[$id] = [...$movement, 'settled' => $this->stored($id)->settles->amount->cents ?? 0];

        return "$year the rest of ".$this->inWords($movement)." is spent on $name";
    }

    private function deletes(string $id): ?string
    {
        $movement = $this->paper->movements[$id];

        if (! $this->isPossible($id, null)) {
            return null;
        }

        $this->deleteEntry($id);
        unset($this->paper->movements[$id]);

        return $movement['year'].' deletes '.$this->inWords($movement);
    }

    /**
     * A part of an entry of a year already approved, or all of it, in the oldest one still open
     */
    private function undoes(string $name, int $year, int $cents): ?string
    {
        $left = fn (string $id): int => $this->paper->left($this->paper->movements[$id], self::LAST);
        $ids = array_values(array_filter(array_keys($this->paper->movements), fn (string $id): bool => ! isset($this->open[$this->paper->movements[$id]['year']]) && isset($this->paper->movements[$id]['shares'][$name]) && $left($id) > 0 && ! $this->isAnyClosed($this->paper->movements[$id])));

        if ($ids === []) {
            return null;
        }

        $id = $this->pick($ids);
        $cents = $this->random->getInt(0, 1) === 0 ? $left($id) : min($cents, $left($id));
        $before = $this->paper->movements[$id];
        $after = $before;
        $after['undone']['new'] = ['year' => $year, 'amount' => $cents, 'shares' => array_map(static fn (array $share): int => $share['amount'], $before['shares']), 'settled' => 0];

        if ($before['isIncome'] && ! $this->isPossible($id, $after)) {
            return null;
        }

        $reversal = $this->reverse($id, new ReversalDataDTO(new DateTimeImmutable($year.'-02-02'), Money::fromCents($cents), 'Contraasiento', 'Error'));
        $after = $before;
        $after['undone'][$reversal->id] = $this->undone($reversal, $year);
        $this->paper->movements[$id] = $after;
        $said = "$year undoes ".intdiv($cents, 100).' of '.$this->inWords($before);

        // What is left of it is still what was left of the grant, as far as it was
        if (isset($before['shares'][(string) $before['settles']]) && ! $before['isWhole']) {
            $this->assertSame(
                min($this->paper->settledLeft($before, self::LAST), $this->paper->shareLeft($after, (string) $before['settles'], self::LAST)),
                $this->paper->settledLeft($after, self::LAST), implode("\n", [...$this->told, $said]),
            );
        }

        return $said;
    }

    /**
     * What it undid may be settled otherwise since, and only then it stays
     */
    private function undoesLess(int $year, bool $isSome): ?string
    {
        $ids = [];

        foreach ($this->paper->movements as $of => $movement) {
            foreach ($movement['undone'] as $id => $undone) {
                if ($undone['year'] === $year && ! $this->isAnyClosed($movement)) {
                    $ids[$id] = $of;
                }
            }
        }

        if ($ids === []) {
            return null;
        }

        $id = $this->pick(array_keys($ids));
        $movement = $this->paper->movements[$ids[$id]];
        $was = $movement['undone'][$id];
        $cents = $isSome ? $was['amount'] - 5_000 : 0;
        $after = $movement;
        unset($after['undone'][$id]);

        // Nor is more given back than came in
        if (($isSome && $cents <= 0) || ! $this->isPossible($ids[$id], $after)) {
            return null;
        }

        $entry = null;
        $refused = $this->tries(function () use ($id, $isSome, $cents, $was, $movement, $year, &$entry): void {
            if (! $isSome) {
                $this->deleteEntry($id);

                return;
            }

            $entry = $this->editEntry($id, $this->entryData(
                $this->stored($id)->kind, $cents, $year.'-02-02', categoryId: $this->stored($id)->categoryId, notes: 'Error',
                grants: array_values(array_filter(array_map(fn (string $name, int $share): ?GrantShare => min($share, $cents) === 0 ? null : $this->share($this->grants[$name], GrantShareKind::from($movement['shares'][$name]['kind']), min($share, $cents)), array_keys($was['shares']), $was['shares']))),
            ));
        });

        // Of an entry of several, what is undone and what is left have to be of each of them
        if (in_array($refused, [EntryRefusal::UndoneShares, EntryRefusal::SharedTooMuch], true)) {
            return null;
        }

        $said = "$year undoes ".intdiv($cents, 100).' and not '.intdiv($was['amount'], 100).' of '.$this->inWords($movement);

        if ($refused instanceof EntryRefusal) {
            $this->assertSame(EntryRefusal::PendingSettled, $refused, implode("\n", [...$this->told, $said]));
            $this->assertLessThan($was['settled'], $this->leftOf($this->pendings[(string) $movement['settles']]), implode("\n", [...$this->told, $said]));

            return $said.': refused';
        }

        $this->paper->movements[$ids[$id]] = $entry instanceof Entry ? [...$after, 'undone' => [...$after['undone'], $id => $this->undone($entry, $year)]] : $after;

        return $said;
    }

    private function givesUp(string $name, int $year): ?string
    {
        $left = $this->leftOf($this->pendings[$name]);

        // In one of two years still open only when nothing settled it in the other one
        if ($left <= 0 || $year !== $this->lastOpen()) {
            return null;
        }

        $writeOff = $this->writeOff($this->pendings[$name], $this->open[$year], 'Otros ingresos', 'No hay que devolverlo');
        $this->writeOffs[$writeOff->id] = [$name, $year, $left];
        $this->paper->givenUp[$name][$year] = ($this->paper->givenUp[$name][$year] ?? 0) + $left;

        return "$year gives up ".intdiv($left, 100)." of $name";
    }

    private function waitsForItAgain(): ?string
    {
        $ids = array_keys(array_filter($this->writeOffs, fn (array $writeOff): bool => isset($this->open[$writeOff[1]])));

        if ($ids === []) {
            return null;
        }

        $id = $this->pick($ids);
        [$name, $year, $cents] = $this->writeOffs[$id];
        app(PendingServiceInterface::class)->undoWriteOff($id, null);
        $this->paper->givenUp[$name][$year] -= $cents;
        unset($this->writeOffs[$id]);

        return "$year waits again for ".intdiv($cents, 100)." of $name";
    }

    private function cuts(string $name): ?string
    {
        if ($this->paper->grants[$name]['granted'] <= 40_000) {
            return null;
        }

        $this->paper->grants[$name]['granted'] -= 20_000;
        $this->closeGrant($this->grants[$name]->id, $this->data($name));

        return "$name cut to ".intdiv($this->paper->grants[$name]['granted'], 100);
    }

    private function closes(string $name): string
    {
        $isClosed = $this->paper->grants[$name]['isClosed'] = ! $this->paper->grants[$name]['isClosed'];
        $this->closeGrant($this->grants[$name]->id, $this->data($name));

        return $name.($isClosed ? ' closed' : ' opened again');
    }

    /**
     * Nothing changes: it is opened again as it was
     */
    private function closesTheYear(): string
    {
        $year = $this->open[$this->firstOpen()];
        $this->closed($year);
        $this->compares();
        $this->reopenYear($year->id);

        return 'the year closed and opened again';
    }

    /**
     * To the next year, with the one before still open or approved, or the one before is approved at last
     */
    private function goesOn(): ?string
    {
        [$first, $last] = [$this->firstOpen(), $this->lastOpen()];

        if ($first === $last && $last === self::LAST) {
            return null;
        }

        $isLeftOpen = $first === $last && $this->random->getInt(0, 1) === 0;

        if (! $isLeftOpen) {
            $this->approved($this->open[$first]);
            unset($this->open[$first]);
        }

        if ($first === $last) {
            $this->travelTo(($last + 1).'-06-15 10:00:00');
            $this->open[$last + 1] = app(FiscalYearServiceInterface::class)->openNext(null);
        }

        return $isLeftOpen ? 'a new year, with the one before open' : $first.' approved';
    }

    /**
     * In every year that is open: that they balance, the result and what is owed. Or never less than what is
     * owed, while nobody said that something was what was left
     */
    private function compares(): void
    {
        $steps = implode("\n", $this->told);

        foreach ($this->pendings as $name => $id) {
            $this->assertGreaterThanOrEqual(0, $this->leftOf($id), $steps."\n".$name);
        }

        foreach ($this->open as $calendar => $year) {
            $accounts = app(ClosingServiceInterface::class)->show($year->id)->accounts;
            $sum = static fn (BalanceSection $section): int => array_sum(array_map(static fn (BalanceItem $item): int => $item->amount->cents, $accounts->balance->of($section)));
            $owed = $sum(BalanceSection::Payables) + $sum(BalanceSection::GrantsUnspent);
            $toCome = $sum(BalanceSection::GrantsReceivable);
            $in = $steps."\nin ".$calendar;
            $this->worth[$calendar] = $this->paper->cash($calendar) - $owed + $toCome;
            $this->assertSame([0, $this->worth[$calendar] - $this->worth[$calendar - 1]], [$accounts->balance->gap()->cents, $accounts->balance->surplus->cents], $in);

            // One closed is what it was in the end, so a year before the last one says what came later too
            if ($calendar < $this->lastOpen() && array_any($this->paper->grants, static fn (array $grant): bool => $grant['isClosed'])) {
                continue;
            }

            $this->paper->isKnown($calendar)
                ? $this->assertSame($this->paper->owedInAll($calendar), $owed - $toCome, $in)
                : $this->assertGreaterThanOrEqual($this->paper->owed($calendar), $owed, $in);
        }
    }

    /**
     * @param  callable(): mixed  $does
     */
    private function tries(callable $does): ?EntryRefusal
    {
        try {
            $does();
        } catch (EntryRefusedException $refused) {
            return $refused->reason;
        }

        return null;
    }

    /**
     * @template T of int|string
     *
     * @param  non-empty-list<T>  $of
     * @return T
     */
    private function pick(array $of): int|string
    {
        return $of[$this->random->getInt(0, count($of) - 1)];
    }

    /**
     * Those of a year that can be changed, of a grant when it is said
     *
     * @return list<string>
     */
    private function ofYear(int $year, ?string $name = null): array
    {
        return array_keys(array_filter($this->paper->movements, fn (array $movement): bool => $movement['year'] === $year && ($name === null || isset($movement['shares'][$name])) && ! $this->isAnyClosed($movement)));
    }

    private function firstOpen(): int
    {
        return array_key_first($this->open) ?? $this->fail('One is always open');
    }

    private function lastOpen(): int
    {
        return array_key_last($this->open) ?? $this->fail('One is always open');
    }

    /**
     * @param  Movement  $movement
     */
    private function isAnyClosed(array $movement): bool
    {
        return array_any(array_keys($movement['shares']), fn (string $name): bool => $this->paper->grants[$name]['isClosed']);
    }

    /**
     * Whether it could happen: nothing moves in a grant that is closed, and in no year more was given back of
     * one than had come in
     *
     * @param  Movement|null  $after  how the entry would be; null when it goes
     */
    private function isPossible(string $id, ?array $after): bool
    {
        if ($after !== null && $this->isAnyClosed($after)) {
            return false;
        }

        $paper = clone $this->paper;
        unset($paper->movements[$id]);
        $paper->movements = $after === null ? $paper->movements : [...$paper->movements, $id => $after];

        return array_all(array_keys($paper->grants), static fn (string $name): bool => array_all(range(2026, self::LAST), static fn (int $year): bool => $paper->grants[$name]['before'] + $paper->movedOf($name, 'received', $year) - $paper->movedOf($name, 'repaid', $year) >= 0));
    }

    /**
     * @return array{year: int, amount: int, shares: array<string, int>, settled: int}
     */
    private function undone(Entry $reversal, int $year): array
    {
        $shares = $reversal->grants->byGrant();

        return ['year' => $year, 'amount' => $reversal->amount->cents, 'shares' => array_map(static fn (Grant $grant): int => $shares[$grant->id]->amount->cents ?? 0, $this->grants), 'settled' => $reversal->settles->amount->cents ?? 0];
    }

    /**
     * @param  Movement  $movement
     */
    private function inWords(array $movement): string
    {
        $shares = array_map(static fn (string $name, array $share): string => $name.' '.$share['kind'].' '.intdiv($share['amount'], 100), array_keys($movement['shares']), $movement['shares']);

        return intdiv($movement['amount'], 100).' ('.implode(', ', $shares).')'.($movement['settles'] === null ? '' : ' of what was left of '.$movement['settles']);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Money>
     */
    private function amountsOf(array $ids): array
    {
        return array_combine($ids, array_map(fn (string $id): Money => Money::fromCents($this->paper->movements[$id]['amount']), $ids));
    }

    private function stored(string $id): Entry
    {
        return app(EntryRepositoryInterface::class)->find($id) ?? $this->fail('It is there');
    }

    /**
     * @param  array<string, array{kind: string, amount: int}>  $shares
     */
    private function categoryOf(array $shares): ?string
    {
        return match (array_first($shares)['kind'] ?? null) {
            'received' => $this->usual('Subvenciones de la actividad'),
            'repaid' => $this->usual('Reintegro de subvenciones'),
            default => null,
        };
    }

    private function data(string $name): GrantDataDTO
    {
        $grant = $this->paper->grants[$name];

        return $this->grantData($this->activity, $grant['isClosed'] ? GrantStatus::Closed : GrantStatus::Granted, [
            'reference' => $name, 'granted' => Money::fromCents($grant['granted']), 'grantedOn' => new DateTimeImmutable('2025-10-01'),
            'before' => new GrantBefore(Money::fromCents($grant['before']), Money::fromCents($grant['spent']), [$this->pendings[$name]]),
        ]);
    }
}
