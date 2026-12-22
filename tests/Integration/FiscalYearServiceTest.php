<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

final class FiscalYearServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-06-15 10:00:00');
    }

    public function test_there_is_no_next_year_before_the_first(): void
    {
        $this->assertFalse($this->years()->hasYears());
        $this->assertSame(FiscalYearRefusal::NotStarted, $this->years()->nextRefusal());
        $this->assertNotInstanceOf(FiscalYear::class, $this->years()->next());
        $this->assertRefused(FiscalYearRefusal::NotStarted, fn () => $this->years()->openNext(null));
    }

    public function test_the_next_one_opens_whatever_the_state_of_the_last(): void
    {
        $actor = UserModel::factory()->create();
        $this->firstYear('2025-01-01');

        // The last one still open
        $this->assertSame('2026', $this->years()->next()?->label);
        $second = $this->years()->openNext($actor->id);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $second->id, 'position' => 2, 'label' => '2026', 'opened_by' => $actor->id]);
        // The first one closed, waiting for the assembly
        $this->closed($this->year('2025'));
        $this->assertSame('2027', $this->years()->openNext(null)->label);
    }

    public function test_no_more_than_one_year_ahead_is_opened(): void
    {
        $this->firstYear('2027-01-01');
        $this->years()->openNext(null);

        $this->assertSame(FiscalYearRefusal::LastNotUnderWay, $this->years()->nextRefusal());
        $this->assertRefused(FiscalYearRefusal::LastNotUnderWay, fn () => $this->years()->openNext(null));
        $this->travelTo('2028-01-01 12:00:00');
        $this->assertSame('2029', $this->years()->openNext(null)->label);
    }

    public function test_today_is_the_display_zone_s(): void
    {
        $this->useUtcStorage();
        $this->firstYear('2027-01-01');
        $this->years()->openNext(null);

        // 23:30 UTC on New Year's Eve is already 2028 in Madrid
        $this->travelTo('2027-12-31 23:30:00');

        $this->assertNotInstanceOf(FiscalYearRefusal::class, $this->years()->nextRefusal());
    }

    public function test_years_are_closed_in_order_and_one_waits_for_the_assembly_at_a_time(): void
    {
        $first = $this->firstYear('2025-01-01');
        $second = $this->years()->openNext(null);

        $this->assertRefused(FiscalYearRefusal::EarlierNotApproved, fn () => $this->years()->close($second->id));
        $this->assertSame(FiscalYearStatus::Closed, $this->years()->close($first->id)->status);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $first->id, 'status' => 'closed', 'unapproved' => true]);
        $this->assertRefused(FiscalYearRefusal::EarlierNotApproved, fn () => $this->years()->close($second->id));

        $this->assertSame(FiscalYearStatus::Approved, $this->years()->approve($first->id)->status);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $first->id, 'status' => 'approved', 'unapproved' => null]);
        $this->assertSame(FiscalYearStatus::Closed, $this->years()->close($second->id)->status);
    }

    public function test_a_closed_year_is_reopened_and_an_approved_one_never(): void
    {
        $year = $this->closed($this->firstYear('2025-01-01'));

        $this->assertSame(FiscalYearStatus::Open, $this->years()->reopen($year->id)->status);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $year->id, 'status' => 'open', 'unapproved' => null]);
        $this->approved($year);
        $this->assertRefused(FiscalYearRefusal::Approved, fn () => $this->years()->reopen($year->id));
    }

    public function test_the_table_itself_keeps_one_year_waiting_for_the_assembly(): void
    {
        $this->firstYear('2025-01-01');
        $second = $this->years()->openNext(null);
        TreasuryFiscalYearModel::query()->whereKeyNot($second->id)->sole()->fill(['status' => 'closed'])->save();

        $this->expectException(QueryException::class);

        TreasuryFiscalYearModel::query()->findOrFail($second->id)->fill(['status' => 'closed'])->save();
    }

    public function test_only_the_last_year_is_deleted_and_only_while_it_is_open(): void
    {
        $first = $this->firstYear('2025-01-01');
        $second = $this->years()->openNext(null);

        $this->assertSame(FiscalYearRefusal::NotLast, $this->years()->deletionRefusal($first->id));
        $this->assertRefused(FiscalYearRefusal::NotLast, fn () => $this->years()->delete($first->id, null));
        $this->years()->delete($second->id, null);
        $this->assertSame(['2025'], TreasuryFiscalYearModel::query()->pluck('label')->all());

        $this->closed($first);
        $this->assertRefused(FiscalYearRefusal::NotOpen, fn () => $this->years()->delete($first->id, null));
        $this->years()->approve($first->id);
        $this->assertRefused(FiscalYearRefusal::Approved, fn () => $this->years()->delete($first->id, null));
    }

    public function test_the_first_year_goes_with_all_it_opened_with_and_may_be_opened_again(): void
    {
        $bank = $this->anAccount();
        $opening = $this->opening(
            [$bank->id => 100],
            [$this->equity(EquityKind::Loan, 'Préstamo', 10)],
            [$this->pending(PendingDirection::Payable, 'Luz', 5)],
        );
        $actor = UserModel::factory()->create();
        $year = $this->firstYear('2025-01-01', $opening);

        $this->years()->delete($year->id, $actor->id);

        foreach (['treasury_fiscal_years', 'treasury_opening_balances', 'treasury_opening_equity', 'treasury_pendings'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        // The loan is only of the catalogue again, and opening with it once more takes it over
        $this->assertDatabaseHas('treasury_categories', ['name' => 'Préstamo', 'type' => 'equity']);
        $this->assertDatabaseCount('treasury_accounts', 1);
        $this->assertSame([
            ['created', null, []],
            ['deleted', $actor->id, [
                'balance Banco: 100 → 0',
                'equity_name Préstamo: Préstamo → -',
                'equity_kind Préstamo: loan → -',
                'equity_amount Préstamo: 10 → -',
                'pending_concept Luz: Luz → -',
                'pending_direction Luz: payable → -',
                'pending_amount Luz: 5 → -',
            ]],
        ], $this->history(ChangeSubject::Opening, $year->id));
        $this->assertNotSame([], app(OpeningServiceInterface::class)->startChoices());
        $this->assertSame('2026', $this->firstYear('2026-01-01', $opening)->label);
    }

    public function test_a_year_deleted_leaves_who_did_it_in_the_log_and_nothing_else(): void
    {
        $actor = UserModel::factory()->create();
        $year = $this->firstYear('2025-01-01');
        $log = Log::spy();

        $this->years()->delete($year->id, $actor->id);

        $log->shouldHaveReceived('info')->once()->with('Treasury fiscal year deleted', ['actor_id' => $actor->id, 'fiscal_year_id' => $year->id]);
    }

    public function test_a_refused_deletion_leaves_nothing_in_the_log(): void
    {
        $first = $this->firstYear('2025-01-01');
        $this->years()->openNext(null);
        $log = Log::spy();

        $this->assertRefused(FiscalYearRefusal::NotLast, fn () => $this->years()->delete($first->id, null));

        $log->shouldNotHaveReceived('info');
    }

    public function test_the_tables_themselves_keep_a_year_with_an_opening(): void
    {
        $bank = $this->anAccount();
        $openings = [
            'balances' => $this->opening([$bank->id => 100]),
            'equity' => $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 10)]),
            'pendings' => $this->opening([$bank->id => 0], [], [$this->pending(PendingDirection::Payable, 'Luz', 5)]),
        ];

        foreach ($openings as $what => $opening) {
            $year = $this->firstYear('2025-01-01', $opening);

            try {
                DB::transaction(static fn () => TreasuryFiscalYearModel::query()->whereKey($year->id)->delete());
                $this->fail($what.' should keep it');
            } catch (QueryException $e) {
                $this->assertStringStartsWith('23', (string) $e->getCode(), $what);
            }

            $this->years()->delete($year->id, null);
        }
    }

    public function test_a_year_that_does_not_exist_is_not_found(): void
    {
        $this->expectException(FiscalYearNotFoundException::class);

        $this->years()->close('019b0000-0000-7000-8000-000000000000');
    }

    public function test_deleting_the_account_of_whoever_opened_it_keeps_the_year(): void
    {
        $actor = UserModel::factory()->create();
        $this->firstYear('2025-01-01');
        $year = $this->years()->openNext($actor->id);

        $actor->forceDelete();

        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $year->id, 'opened_by' => null]);
    }

    private function years(): FiscalYearServiceInterface
    {
        return app(FiscalYearServiceInterface::class);
    }

    private function year(string $label): FiscalYear
    {
        $id = TreasuryFiscalYearModel::query()->where('label', $label)->sole()->id;

        return app(FiscalYearRepositoryInterface::class)->find($id) ?? $this->fail('No such year');
    }

    private function assertRefused(FiscalYearRefusal $reason, callable $change): void
    {
        try {
            $change();
            $this->fail('It should be refused');
        } catch (FiscalYearRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
