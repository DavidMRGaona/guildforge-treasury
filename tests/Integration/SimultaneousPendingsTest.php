<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\PendingRefusedException;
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
