<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Infrastructure\Services\UsualCategories;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Throwable;

/**
 * Somebody closes or approves a year while something else is written, on two connections of
 * PostgreSQL: whoever comes second waits, and then is told
 */
final class SimultaneousClosingsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    private string $read = '';

    public function test_an_entry_being_written_is_not_left_out_of_what_is_closed(): void
    {
        $this->atOnce(
            before: static function (): void {},
            first: fn () => $this->anEntry(),
            second: fn () => $this->closings()->close($this->year->id, $this->read, null),
            told: static fn (Throwable $e): bool => $e instanceof FiscalYearRefusedException && $e->reason === FiscalYearRefusal::ChangedMeanwhile,
        );
    }

    public function test_nothing_is_written_in_a_year_being_closed(): void
    {
        $this->atOnce(
            before: static function (): void {},
            first: fn () => $this->closings()->close($this->year->id, $this->read, null),
            second: fn () => $this->anEntry(),
            told: static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::YearClosed,
        );
    }

    public function test_a_year_a_payment_is_changing_is_not_approved(): void
    {
        $this->atOnce(
            before: function (): void {
                $this->closings()->close($this->year->id, $this->read, null);
                $this->paid();
            },
            first: static fn () => app(PaymentFollowerInterface::class)->settle(InMemoryPaymentSource::TYPE, self::FEE),
            second: fn () => $this->closings()->approve($this->year->id, new DateTimeImmutable('2027-01-20'), 'Acta 1/2027', $this->read, null),
            told: static fn (Throwable $e): bool => $e instanceof FiscalYearRefusedException && $e->reason === FiscalYearRefusal::Outdated,
        );
    }

    /**
     * What the first one does is not saved yet when the second one tries, which waits; once it is, the
     * second one tries again and is told
     *
     * @param  Closure(Throwable): bool  $told
     */
    private function atOnce(Closure $before, Closure $first, Closure $second, Closure $told): void
    {
        $this->onTwoConnections(function (string $other) use ($before, $first, $second, $told): void {
            $this->travelTo('2027-02-01 10:00:00');
            Queue::fake();
            InMemoryPaymentSource::install($this->app);
            app(UsualCategories::class)->create();
            $accounts = $this->accountsOnTwoConnections();
            $this->year = $this->firstYear(opening: $this->opening(array_fill_keys($accounts, 0)));
            $this->followPayments();
            $this->read = $this->closings()->show($this->year->id)->fingerprint();
            $before();
            $this->read = $this->closings()->show($this->year->id)->fingerprint();

            $one = DB::getDefaultConnection();
            DB::beginTransaction();
            $first();

            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($second, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_locks'));

            DB::connection($one)->commit();
            $this->assertThrows($second, $told);
        });
    }

    private function closings(): ClosingServiceInterface
    {
        return app(ClosingServiceInterface::class);
    }
}
