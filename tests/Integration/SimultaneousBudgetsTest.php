<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\BudgetRefusal;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Exceptions\BudgetRefusedException;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * Somebody approves a draft while another person is saving it: what is approved is what was read,
 * or nothing
 */
final class SimultaneousBudgetsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_who_approves_waits_for_who_saves_and_is_told(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $first = DB::getDefaultConnection();
            $year = $this->firstYear();
            $owner = BudgetOwner::fiscalYear($year->id);
            $this->aCategory('Local');
            $this->aCategory('Regalos', ModelLine::GrantsAndDonations);
            $this->aDraft($owner, ['Local' => 100]);
            $read = $this->readDraft($owner);
            $approve = static fn (): Budget => app(BudgetServiceInterface::class)->approve($year->id, new DateTimeImmutable('2026-03-14'), 'Acta 1/2026', $read, null);

            DB::beginTransaction();
            $this->saveDraft($owner, ['Local' => 100, 'Regalos' => 200]);

            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($approve, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_locks'));

            DB::connection($first)->commit();
            $this->assertThrows($approve, static fn (Throwable $e): bool => $e instanceof BudgetRefusedException && $e->reason === BudgetRefusal::ChangedMeanwhile);
            $this->assertDatabaseHas('treasury_budgets', ['status' => 'draft']);
        });
    }
}
