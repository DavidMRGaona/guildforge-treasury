<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\PendingRefusedException;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * Two people settle the same thing at once, on two connections of PostgreSQL. Entries share the lock
 * of the treasury, so only that of the pending makes the second one wait.
 */
final class SimultaneousPendingsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_two_entries_never_settle_more_than_there_is(): void
    {
        $this->atOnce(
            'treasury_pendings',
            fn (PendingItem $pending) => $this->anEntry(cents: 9_000, on: '2026-02-01', settles: $pending->id),
            static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::PendingSettled,
        );
    }

    public function test_it_is_not_given_up_while_somebody_pays_it(): void
    {
        $this->atOnce(
            'treasury_locks',
            fn (PendingItem $pending, FiscalYear $year) => $this->writeOff($pending->id, $year, 'Otros ingresos'),
            static fn (Throwable $e): bool => $e instanceof PendingRefusedException && $e->reason === PendingRefusal::NothingLeft,
        );
    }

    /**
     * Of the 90 € left of a grant, an entry settles 40 €. While somebody gives back 30 €, somebody else spends on
     * the grant the 50 € more of that entry: they settle what is left then, and not what was
     */
    public function test_sharing_more_of_an_entry_waits_for_who_is_settling_the_same(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $first = DB::getDefaultConnection();
            $this->firstYear(opening: $this->opening([$this->anAccount()->id => 100_000], [], [$this->pending(PendingDirection::Payable, 'Sin gastar', 9_000)]));
            $category = $this->aCategory('Imprenta')->id;
            $left = $this->pendingCalled('Sin gastar');
            $grant = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, data: ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(9_000), pendingIds: [$left])]), null);
            $entry = $this->anEntry(cents: 9_000, on: '2026-02-01', categoryId: $category, grants: [$this->share($grant, GrantShareKind::Spent, 4_000)], settles: $left);
            $shares = fn () => app(EntryServiceInterface::class)->spendOnGrant($grant->id, [$entry->id => Money::fromCents(5_000)], null);

            DB::beginTransaction();
            $this->anEntry(cents: 3_000, on: '2026-02-01', categoryId: $category, grants: [$this->share($grant, GrantShareKind::Repaid, 3_000)], settles: $left);

            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($shares, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_pendings'));

            DB::connection($first)->commit();
            $shares();
            $this->assertSame(0, $this->leftOf($left));
        });
    }

    /**
     * Somebody pays it whole, and somebody else does something with it meanwhile
     *
     * @param  string  $table  the one the second person waits for
     * @param  Closure(PendingItem, FiscalYear): mixed  $second
     * @param  Closure(Throwable): bool  $told  what they are told once the first one is done
     */
    private function atOnce(string $table, Closure $second, Closure $told): void
    {
        $this->onTwoConnections(function (string $other) use ($table, $second, $told): void {
            $this->travelTo('2026-06-15 10:00:00');
            $first = DB::getDefaultConnection();
            $year = $this->firstYear('2025-01-01');
            $next = app(FiscalYearServiceInterface::class)->openNext(null);
            // A category of its own: the usual ones are gone with what the test before left
            $this->aCategory('Alquiler del local');
            $this->aCategory('Otros ingresos', ModelLine::OtherIncome);
            $pending = $this->aPending($year, categoryId: $this->aCategory('Luz')->id);

            DB::beginTransaction();
            $this->anEntry(cents: 9_000, on: '2026-02-01', settles: $pending->id);

            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows(
                fn () => $second($pending, $next),
                static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), $table),
            );

            DB::connection($first)->commit();
            $this->assertThrows(fn () => $second($pending, $next), $told);
            $this->assertSame(0, $this->leftOf($pending->id));
        });
    }
}
