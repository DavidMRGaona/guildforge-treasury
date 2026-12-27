<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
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
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * A grant of 1.000 € that was under way when the first year started, with less granted after all, with
 * something given back, and closed or not. Every figure of the table was worked out by hand, in euros:
 *
 * - What is owed is what was kept (come in, or still pending as it opened, less what was given back)
 *   over what may be kept: what was spent, up to what was granted. Of one closed, up to what stayed.
 * - What the opening had and nobody had spent is its own matter: whoever said it was to be paid has it
 *   there already, and to whoever did not, giving it back costs then. Only the rest is told here.
 */
final class GrantsCutTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /**
     * `came` and `spent` are of before the first year; `toCollect` and `toPay`, pendings of the opening.
     * `cut` is what was granted after all, in the first year unless `cutLater`. `back` is given back in
     * the first year and `backLater` in the second one, and what was to be paid is given up with it.
     * `approved` tells whether the first year is by then; open, it knows all that came later.
     *
     * @return iterable<string, array{array<string, int|bool>, array{int, int}, array{int, int}}> what is said, and of each year
     *                                                                                            what is owed (to be collected, below zero) and its result
     */
    public static function table(): iterable
    {
        $all = ['came' => 1_000, 'spent' => 1_000];

        // As much granted as at first
        yield 'nothing spent' => [['came' => 1_000], [0, 0], [0, 0]];
        yield 'a part spent' => [['came' => 1_000, 'spent' => 600], [0, 0], [0, 0]];
        yield 'a part spent, some of the rest given back' => [['came' => 1_000, 'spent' => 600, 'backLater' => 100], [0, 0], [0, -100]];
        yield 'a part spent and the rest to be paid, given back' => [['came' => 1_000, 'spent' => 600, 'toPay' => 400, 'backLater' => 400], [0, 0], [0, 0]];
        yield 'the same, closed then' => [['came' => 1_000, 'spent' => 600, 'toPay' => 400, 'backLater' => 400, 'closed' => true], [0, 0], [0, 0]];
        yield 'all spent' => [$all, [0, 0], [0, 0]];
        yield 'all spent, some given back at once' => [[...$all, 'back' => 100], [0, -100], [0, 0]];
        yield 'all spent, some given back later' => [[...$all, 'backLater' => 100], [0, 0], [0, -100]];
        yield 'all spent, some given back later and closed' => [[...$all, 'backLater' => 100, 'closed' => true], [100, -100], [0, 0]];
        yield 'all spent, some given back later and closed, with the year approved' => [[...$all, 'backLater' => 100, 'closed' => true, 'approved' => true], [0, 0], [0, -100]];
        yield 'more spent than granted' => [['came' => 1_000, 'spent' => 1_200], [0, 0], [0, 0]];
        yield 'more spent than came in' => [['came' => 600, 'spent' => 1_000], [-400, 400], [-400, 0]];
        yield 'more spent than came in, and the opening knew' => [['came' => 600, 'spent' => 1_000, 'toCollect' => 400], [0, 0], [0, 0]];
        yield 'more spent than came in, and closed' => [['came' => 600, 'spent' => 1_000, 'closed' => true], [0, 0], [0, 0]];

        // Cut, and still over what was spent
        yield 'cut over what was spent' => [['came' => 1_000, 'spent' => 600, 'cut' => 800], [0, 0], [0, 0]];
        yield 'cut over what was spent, given back' => [['came' => 1_000, 'spent' => 600, 'cut' => 800, 'backLater' => 200], [0, 0], [0, -200]];
        yield 'cut over what was spent, with the rest to be paid' => [['came' => 1_000, 'spent' => 300, 'toPay' => 700, 'cut' => 600], [0, 0], [0, 0]];
        yield 'cut over what was spent, with the rest to be paid, given back' => [['came' => 1_000, 'spent' => 300, 'toPay' => 700, 'cut' => 600, 'backLater' => 700], [0, 0], [0, 0]];
        yield 'cut over what was spent, with the rest to be paid, given back and closed' => [['came' => 1_000, 'spent' => 300, 'toPay' => 700, 'cut' => 600, 'backLater' => 700, 'closed' => true], [0, 0], [0, 0]];
        yield 'cut with nothing spent' => [['came' => 1_000, 'cut' => 800], [0, 0], [0, 0]];
        yield 'cut with nothing spent, given back' => [['came' => 1_000, 'cut' => 800, 'backLater' => 200], [0, 0], [0, -200]];
        yield 'cut with nothing spent and all to be paid' => [['came' => 1_000, 'toPay' => 1_000, 'cut' => 800], [0, 0], [0, 0]];

        // Cut under what was spent
        yield 'cut under' => [[...$all, 'cut' => 800], [200, -200], [200, 0]];
        yield 'cut under, given back at once' => [[...$all, 'cut' => 800, 'back' => 200], [0, -200], [0, 0]];
        yield 'cut under, given back later' => [[...$all, 'cut' => 800, 'backLater' => 200], [200, -200], [0, 0]];
        yield 'cut under, given back later, with the year approved' => [[...$all, 'cut' => 800, 'backLater' => 200, 'approved' => true], [200, -200], [0, 0]];
        yield 'cut under, given back later and closed' => [[...$all, 'cut' => 800, 'backLater' => 200, 'closed' => true], [200, -200], [0, 0]];
        yield 'cut under, given back later and closed, with the year approved' => [[...$all, 'cut' => 800, 'backLater' => 200, 'closed' => true, 'approved' => true], [200, -200], [0, 0]];
        yield 'cut under, a part given back at once and the rest later' => [[...$all, 'cut' => 800, 'back' => 50, 'backLater' => 150, 'closed' => true], [150, -200], [0, 0]];
        yield 'cut under, a part given back later' => [[...$all, 'cut' => 800, 'backLater' => 100], [200, -200], [100, 0]];
        yield 'cut under, a part given back later and closed: the rest was let go' => [[...$all, 'cut' => 800, 'backLater' => 100, 'closed' => true], [100, -100], [0, 0]];
        yield 'cut under and closed without giving anything back' => [[...$all, 'cut' => 800, 'closed' => true], [0, 0], [0, 0]];
        yield 'cut under once the year is approved' => [[...$all, 'cut' => 800, 'cutLater' => true, 'approved' => true], [0, 0], [200, -200]];
        yield 'cut under once the year is approved, and given back' => [[...$all, 'cut' => 800, 'cutLater' => true, 'approved' => true, 'backLater' => 200], [0, 0], [0, -200]];
        yield 'cut under with more spent than came in' => [['came' => 1_000, 'spent' => 1_200, 'cut' => 800], [200, -200], [200, 0]];
        yield 'cut under with more spent than came in, given back and closed' => [['came' => 1_000, 'spent' => 1_200, 'cut' => 800, 'backLater' => 200, 'closed' => true], [200, -200], [0, 0]];
        yield 'cut under what came in and was spent, with less come in' => [['came' => 600, 'spent' => 1_000, 'cut' => 800], [-200, 200], [-200, 0]];

        // Cut under, with something not spent: only what was spent over it is told
        yield 'cut under with a part not spent' => [['came' => 1_000, 'spent' => 900, 'cut' => 600], [300, -300], [300, 0]];
        yield 'cut under with a part not spent, given back' => [['came' => 1_000, 'spent' => 900, 'cut' => 600, 'backLater' => 400], [300, -300], [0, -100]];
        yield 'cut under with a part not spent, given back and closed' => [['came' => 1_000, 'spent' => 900, 'cut' => 600, 'backLater' => 400, 'closed' => true], [300, -300], [0, -100]];
        yield 'cut under with the rest to be paid' => [['came' => 1_000, 'spent' => 900, 'toPay' => 100, 'cut' => 600], [300, -300], [300, 0]];
        yield 'cut under with the rest to be paid, given back' => [['came' => 1_000, 'spent' => 900, 'toPay' => 100, 'cut' => 600, 'backLater' => 400], [300, -300], [0, 0]];
        yield 'cut under with the rest to be paid, given back and closed' => [['came' => 1_000, 'spent' => 900, 'toPay' => 100, 'cut' => 600, 'backLater' => 400, 'closed' => true], [300, -300], [0, 0]];
        yield 'cut under with the rest to be paid, given back and closed, with the year approved' => [['came' => 1_000, 'spent' => 900, 'toPay' => 100, 'cut' => 600, 'backLater' => 400, 'closed' => true, 'approved' => true], [300, -300], [0, 0]];
        yield 'cut under with the rest to be paid, all given back at once' => [['came' => 1_000, 'spent' => 900, 'toPay' => 100, 'cut' => 600, 'back' => 400], [0, -300], [0, 0]];
        yield 'cut under with the rest to be paid, closed without giving anything back' => [['came' => 1_000, 'spent' => 900, 'toPay' => 100, 'cut' => 600, 'closed' => true], [0, 0], [0, 0]];

        // Cut under, with something the opening had to be collected
        yield 'cut under with a part to be collected' => [['came' => 600, 'toCollect' => 400, 'spent' => 1_000, 'cut' => 800], [200, -200], [200, 0]];
        yield 'cut under with a part collected' => [['came' => 600, 'toCollect' => 400, 'collected' => true, 'spent' => 1_000, 'cut' => 800], [200, -200], [200, 0]];
        yield 'cut under with a part collected, given back and closed' => [['came' => 600, 'toCollect' => 400, 'collected' => true, 'spent' => 1_000, 'cut' => 800, 'backLater' => 200, 'closed' => true], [200, -200], [0, 0]];
        yield 'cut under with a part collected and a part not spent' => [['came' => 600, 'toCollect' => 400, 'collected' => true, 'spent' => 700, 'cut' => 600], [100, -100], [100, 0]];
        yield 'cut over what was spent with a part to be collected' => [['came' => 600, 'toCollect' => 400, 'spent' => 500, 'cut' => 800], [0, 0], [0, 0]];
    }

    /**
     * @param  array<string, int|bool>  $said
     * @param  array{int, int}  $first
     * @param  array{int, int}  $second
     */
    #[DataProvider('table')]
    public function test_what_is_owed_and_what_each_year_loses(array $said, array $first, array $second): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $cents = static fn (string $key): int => (int) ($said[$key] ?? 0) * 100;
        $money = static fn (string $key): ?Money => $cents($key) === 0 ? null : Money::fromCents($cents($key));
        $pendings = [
            ...$cents('toCollect') === 0 ? [] : [$this->pending(PendingDirection::Receivable, 'Segundo pago', $cents('toCollect'))],
            ...$cents('toPay') === 0 ? [] : [$this->pending(PendingDirection::Payable, 'Sin gastar', $cents('toPay'))],
        ];
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 200_000], [], $pendings));
        $toCollect = array_map(strval(...), array_values(TreasuryPendingModel::query()->where('concept', 'Segundo pago')->pluck('id')->all()));
        $before = new GrantBefore($money('came'), $money('spent'), $toCollect);
        $activity = $this->anActivity()->id;
        $data = fn (bool $isCut, GrantStatus $status = GrantStatus::Granted) => $this->grantData($activity, $status, [
            'granted' => $isCut ? $money('cut') ?? Money::fromCents(100_000) : Money::fromCents(100_000), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => $before,
        ]);
        $isCutLater = $said['cutLater'] ?? false;
        $grant = app(GrantServiceInterface::class)->create($data($isCutLater === false), null);

        if ($said['collected'] ?? false) {
            $this->anEntry(EntryKind::Income, $cents('toCollect'), categoryId: $this->usual('Subvenciones de la actividad'), settles: $toCollect[0]);
        }

        $this->giveBack($grant, $cents('back'), '2026-05-01', $year);

        if ($said['approved'] ?? false) {
            $this->approved($year);
        }

        $this->travelTo('2027-02-15 10:00:00');
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->editGrant($grant->id, $data(true));
        $this->giveBack($grant, $cents('backLater'), '2027-01-20', $next);

        if ($said['closed'] ?? false) {
            $this->editGrant($grant->id, $data(true, GrantStatus::Closed));
        }

        $this->assertSame([$first, $second], [$this->told($year), $this->told($next)]);
    }

    /**
     * What was to be paid is given up once it is given back, as the guide says
     */
    private function giveBack(Grant $grant, int $cents, string $on, FiscalYear $year): void
    {
        if ($cents === 0) {
            return;
        }

        $this->anEntry(cents: $cents, on: $on, categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, $cents)]);

        foreach (TreasuryPendingModel::query()->where('direction', PendingDirection::Payable->value)->pluck('id') as $id) {
            $this->writeOff((string) $id, $year, 'Otros ingresos', 'Devuelto');
        }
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
