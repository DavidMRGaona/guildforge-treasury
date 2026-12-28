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
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Support\SettleFields;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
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
 */
final class GrantsAtRandomTest extends ModuleTestCase
{
    use CreatesTreasury;

    private const int STEPS = 45;

    private const int CASH = 10_000;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Randomizer $random;

    private OpeningOnPaper $paper;

    private FiscalYear $year;

    private string $pending;

    private string $activity;

    /** @var array<string, Grant> */
    private array $grants = [];

    /** @var array<string, int> the year each entry is of */
    private array $years = [];

    /** @var array<string, string> what each reversal undoes */
    private array $undoes = [];

    /** @var list<string> */
    private array $told = [];

    private int $calendar = 2026;

    /** What there was once what is owed is taken out, when the year started */
    private int $worth;

    /** The same now, as the accounts say it */
    private int $left;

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
                $done = $this->does($this->pick(['A', 'B']));
            }

            $this->told[] = $this->calendar.' '.$done;
            $this->compares();
        }
    }

    private function opens(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->paper = new OpeningOnPaper(bill: $this->random->getInt(0, 2) * 50, cash: self::CASH);
        $before = ['A' => [1_000, 1_000 - 50 * $this->random->getInt(1, 10), 1_000], 'B' => [800, 800 - 50 * $this->random->getInt(1, 6), 1_000]];

        foreach ($before as $name => [$came, $spent, $granted]) {
            $this->paper->opens($name, $came, $spent, $granted);
        }

        $this->year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => self::CASH * 100], [], [$this->pending(PendingDirection::Payable, 'Sin gastar', $this->paper->pending() * 100)]));
        $this->pending = TreasuryPendingModel::query()->sole()->id;
        $this->activity = $this->anActivity()->id;

        foreach (array_keys($before) as $name) {
            $this->grants[$name] = app(GrantServiceInterface::class)->create($this->data($name), null);
        }

        $this->told[] = 'opened with '.json_encode($before).' and a bill of '.$this->paper->bill;
        $this->worth = $this->left = $this->paper->cash() - $this->paper->pending() - $this->paper->owedBesides();
    }

    /**
     * @return string|null what was done; null when there is nothing to do it with
     */
    private function does(string $name): ?string
    {
        $euros = 50 * $this->random->getInt(1, 8);
        $isOpen = ! $this->paper->grants[$name]['isClosed'];
        $ofYear = $this->ofGrant($name, fn (string $id): bool => $this->years[$id] === $this->calendar);
        $back = array_values(array_filter($ofYear, fn (string $id): bool => $this->paper->movements[$id]['kind'] === 'repaid'));
        $what = $this->pick(['back', 'back', 'back', 'loose', 'spend', 'receive', 'change', 'save', 'save', 'save', 'choose', 'link', 'delete', 'undo', 'undo', 'undo', 'undo less', 'undo no more', 'undo no more', 'cut', 'cut', 'bill', 'close', 'close the year', 'approve', 'approve']);

        return match ($what) {
            'back' => $isOpen ? $this->moves($name, 'repaid', $euros, true) : null,
            'loose' => $isOpen && ($this->paper->pendingOf($name) <= 0 || $this->random->getInt(0, 3) === 0) ? $this->moves($name, 'repaid', $euros, false) : null,
            'spend' => $isOpen ? $this->moves($name, 'spent', $this->paper->pendingOf($name) > 0 ? min($euros, $this->paper->pendingOf($name)) : $euros, $this->paper->pendingOf($name) > 0) : null,
            'receive' => $isOpen ? $this->moves($name, 'received', $euros, false) : null,
            'change' => $isOpen && $back !== [] ? $this->saves($this->pick($back), $euros, null) : null,
            'save' => $isOpen && $ofYear !== [] ? $this->saves($this->pick($ofYear), null, null) : null,
            'choose' => $isOpen && $back !== [] ? $this->saves($id = $this->pick($back), null, $this->paper->movements[$id]['settled'] === null) : null,
            'link' => $isOpen ? $this->links(array_values(array_filter($back, fn (string $id): bool => $this->paper->movements[$id]['settled'] === null))) : null,
            'delete' => $isOpen && $ofYear !== [] ? $this->deletes($this->pick($ofYear)) : null,
            'undo' => $isOpen ? $this->undoes($name, $euros) : null,
            'undo less', 'undo no more' => $isOpen ? $this->undoesLess($name, $what === 'undo less') : null,
            'cut' => $this->cuts($name),
            'bill' => $this->paysTheBill(),
            'close' => $this->random->getInt(0, 2) === 0 ? $this->closes($name) : null,
            'close the year' => $this->closesTheYear(),
            default => $this->approves(),
        };
    }

    private function moves(string $name, string $kind, int $euros, bool $settles): ?string
    {
        if ($kind === 'repaid' && $euros > $this->keptOf($name)) {
            return null;
        }

        $entry = null;
        $can = $this->tries(function () use ($name, $kind, $euros, $settles, &$entry): void {
            $entry = $this->anEntry(
                $kind === 'received' ? EntryKind::Income : EntryKind::Expense, $euros * 100, $this->calendar.'-02-01',
                categoryId: $this->categoryOf($kind), activityId: $kind === 'repaid' ? null : $this->activity,
                grants: [$this->share($this->grants[$name], GrantShareKind::from($kind), $euros * 100)], settles: $settles ? $this->pending : null,
            );
        });
        $id = $entry instanceof Entry ? $entry->id : 'refused';
        $expected = $this->paper->move($id, $name, $kind, $euros, $settles);

        if ($can) {
            $this->years[$id] = $this->calendar;
        }

        return $this->said("$name $kind $euros".($settles ? '' : ' without saying it settles'), $can, $expected);
    }

    /**
     * As its form is filled, with another concept and maybe something else
     */
    private function saves(string $id, ?int $euros, ?bool $settles): ?string
    {
        $movement = $this->paper->movements[$id];
        $euros ??= $movement['amount'];
        $settles ??= $movement['settled'] !== null;

        if ($euros > $movement['amount'] + $this->keptOf($movement['grant'])) {
            return null;
        }

        $entry = app(EntryRepositoryInterface::class)->find($id);
        $this->assertInstanceOf(Entry::class, $entry);
        $can = $this->tries(fn () => $this->editEntry($id, $this->entryData(
            $entry->kind, $euros * 100, $entry->occurredOn->format('Y-m-d'), categoryId: $entry->categoryId, concept: 'Paso '.count($this->told), activityId: $entry->activityId,
            grants: [$this->share($this->grants[$movement['grant']], GrantShareKind::from($movement['kind']), $euros * 100)],
            settles: $settles ? $this->pending : null, whole: $settles && SettleFields::fill($entry)[SettleFields::WHOLE] === true,
        )));

        return $this->said("{$movement['grant']} {$movement['kind']} {$movement['amount']} saved as $euros".($settles ? '' : ' without saying it settles'), $can, $this->paper->move($id, $movement['grant'], $movement['kind'], $euros, $settles));
    }

    /**
     * @param  list<string>  $ids
     */
    private function links(array $ids): ?string
    {
        if ($ids === []) {
            return null;
        }

        sort($ids);
        $before = clone $this->paper;
        $amounts = [];

        foreach ($ids as $id) {
            $amounts[$id] = Money::fromCents($this->paper->movements[$id]['amount'] * 100);
        }

        $can = $this->tries(fn () => app(EntryServiceInterface::class)->settlePending($this->pending, $amounts, null));
        $expected = array_all($ids, fn (string $id): bool => $this->paper->move($id, $this->paper->movements[$id]['grant'], 'repaid', $this->paper->movements[$id]['amount'], true));
        $this->paper = $expected ? $this->paper : $before;

        return $this->said(count($ids).' linked', $can, $expected);
    }

    private function deletes(string $id): string
    {
        $movement = $this->paper->movements[$id];
        $this->deleteEntry($id);
        unset($this->paper->movements[$id], $this->years[$id]);

        return "{$movement['grant']} {$movement['kind']} {$movement['amount']} deleted";
    }

    private function undoes(string $name, int $euros): ?string
    {
        $ids = $this->year->isOpen() ? $this->ofGrant($name, fn (string $id): bool => $this->years[$id] < $this->calendar && $this->paper->movements[$id]['kind'] === 'repaid' && $this->leftOfEntry($id) > 0) : [];

        if ($ids === []) {
            return null;
        }

        $id = $this->pick($ids);
        $euros = min($euros, $this->leftOfEntry($id));
        $reversal = $this->reverse($id, new ReversalDataDTO(new DateTimeImmutable($this->calendar.'-02-02'), Money::fromCents($euros * 100), 'Contraasiento', 'Error', new GrantShareList([$this->share($this->grants[$name], GrantShareKind::Repaid, $euros * 100)])));
        $this->years[$reversal->id] = $this->calendar;
        $this->undoes[$reversal->id] = $id;

        return $this->said("$name undoes $euros of {$this->paper->movements[$id]['amount']}", true, $this->paper->undo($id, $reversal->id, $euros));
    }

    private function undoesLess(string $name, bool $isSome): ?string
    {
        $ids = array_keys(array_filter($this->undoes, fn (string $of, string $id): bool => $this->years[$id] === $this->calendar && $this->paper->movements[$of]['grant'] === $name, ARRAY_FILTER_USE_BOTH));

        if ($ids === []) {
            return null;
        }

        $id = $this->pick($ids);
        $of = $this->undoes[$id];
        $was = $this->paper->movements[$of]['undone'][$id]['amount'];
        $euros = $isSome ? $was - 50 : 0;

        // Nor is more given back than came in
        if (($isSome && $euros <= 0) || $was - $euros > $this->keptOf($name)) {
            return null;
        }

        $can = $this->tries(fn () => $isSome
            ? $this->editEntry($id, $this->entryData(cents: $euros * 100, on: $this->calendar.'-02-02', notes: 'Error', grants: [$this->share($this->grants[$name], GrantShareKind::Repaid, $euros * 100)]))
            : $this->deleteEntry($id));

        if ($can && ! $isSome) {
            unset($this->undoes[$id], $this->years[$id]);
        }

        return $this->said("$name undoes $euros instead of $was of {$this->paper->movements[$of]['amount']}", $can, $this->paper->undo($of, $id, $euros));
    }

    private function cuts(string $name): ?string
    {
        if ($this->paper->grants[$name]['granted'] <= 400) {
            return null;
        }

        $this->paper->grants[$name]['granted'] -= 200;
        $this->closeGrant($this->grants[$name]->id, $this->data($name));

        return "$name cut to {$this->paper->grants[$name]['granted']}";
    }

    private function paysTheBill(): ?string
    {
        if ($this->paper->bill === 0) {
            return null;
        }

        $this->anEntry(cents: $this->paper->bill * 100, on: $this->calendar.'-02-01', settles: $this->pending);
        $this->paper->cash -= $this->paper->bill;
        $this->paper->bill = 0;

        return 'the bill is paid';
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
        $this->closed($this->year);
        $this->compares();
        $this->reopenYear($this->year->id);

        return 'the year closed and opened again';
    }

    private function approves(): ?string
    {
        if ($this->calendar === 2029) {
            return null;
        }

        $this->approved($this->year);
        $this->worth = $this->left;
        $this->calendar++;
        $this->travelTo($this->calendar.'-06-15 10:00:00');
        $this->year = app(FiscalYearServiceInterface::class)->openNext(null);

        return 'a new year';
    }

    /**
     * What is pending, the result and what the grants owe besides; or never less than what is owed, while the
     * ledger cannot know whose what is pending is
     */
    private function compares(): void
    {
        $accounts = app(ClosingServiceInterface::class)->show($this->year->id)->accounts;
        $sum = static fn (BalanceSection $section): int => intdiv(array_sum(array_map(static fn (BalanceItem $item): int => $item->amount->cents, $accounts->balance->of($section))), 100);
        $steps = implode("\n", $this->told);
        $besides = $sum(BalanceSection::GrantsUnspent) - $sum(BalanceSection::GrantsReceivable);
        $this->assertSame([0, $this->paper->pending()], [$accounts->balance->gap()->cents, $sum(BalanceSection::Payables)], $steps);

        $this->left = $this->paper->cash() - $sum(BalanceSection::Payables) - $besides;
        $this->assertSame($this->left - $this->worth, intdiv($accounts->balance->surplus->cents, 100), $steps);

        if (! $this->paper->isKnown()) {
            $this->assertGreaterThanOrEqual($this->paper->owed(), $sum(BalanceSection::Payables) + $sum(BalanceSection::GrantsUnspent), $steps);

            return;
        }

        $this->assertSame($this->paper->owedBesides(), $besides, $steps);
    }

    /**
     * @param  callable(): mixed  $does
     */
    private function tries(callable $does): bool
    {
        try {
            $does();
        } catch (EntryRefusedException) {
            return false;
        }

        return true;
    }

    private function said(string $what, bool $can, bool $expected): string
    {
        $this->assertSame($expected, $can, implode("\n", [...$this->told, $what]));

        return $what.($can ? '' : ': refused');
    }

    /**
     * @template T of string
     *
     * @param  non-empty-list<T>  $of
     * @return T
     */
    private function pick(array $of): string
    {
        return $of[$this->random->getInt(0, count($of) - 1)];
    }

    /**
     * @param  callable(string): bool  $is
     * @return list<string>
     */
    private function ofGrant(string $name, callable $is): array
    {
        return array_values(array_filter(array_keys($this->paper->of($name)), $is));
    }

    /**
     * What came in of a grant and was not given back
     */
    private function keptOf(string $name): int
    {
        $kept = $this->paper->grants[$name]['before'];

        foreach (array_keys($this->paper->of($name)) as $id) {
            $kept += $this->leftOfEntry($id) * match ($this->paper->movements[$id]['kind']) {
                'received' => 1,
                'repaid' => -1,
                default => 0,
            };
        }

        return $kept;
    }

    private function leftOfEntry(string $id): int
    {
        return $this->paper->movements[$id]['amount'] - array_sum(array_column($this->paper->movements[$id]['undone'], 'amount'));
    }

    private function categoryOf(string $kind): ?string
    {
        return match ($kind) {
            'received' => $this->usual('Subvenciones de la actividad'),
            'repaid' => $this->usual('Reintegro de subvenciones'),
            default => null,
        };
    }

    private function data(string $name): GrantDataDTO
    {
        $grant = $this->paper->grants[$name];

        return $this->grantData($this->activity, $grant['isClosed'] ? GrantStatus::Closed : GrantStatus::Granted, [
            'reference' => $name, 'granted' => Money::fromCents($grant['granted'] * 100), 'grantedOn' => new DateTimeImmutable('2025-10-01'),
            'before' => new GrantBefore(Money::fromCents($grant['before'] * 100), Money::fromCents($grant['spent'] * 100)),
        ]);
    }
}
