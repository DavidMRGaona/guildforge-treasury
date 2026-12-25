<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\HistoryRetentionInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Services\HistoryRetention;
use Modules\Treasury\Jobs\ForgetOldHistoryJob;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * The old changes go every night, as long as the site says and never what the next assembly may ask about
 */
final class HistoryRetentionTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->year = $this->firstYear();
        // The traces of the opening are not what is counted here
        TreasuryChangeModel::query()->delete();
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InternalLogs, 1));
    }

    public function test_what_is_older_than_the_period_goes(): void
    {
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2027-08-01 10:00:00');
        $old = $this->aChangeOn('2026-08-01 09:59:59');
        $recent = $this->aChangeOn('2026-08-01 10:00:00');

        ForgetOldHistoryJob::dispatchSync();

        $this->assertDatabaseMissing('treasury_changes', ['id' => $old]);
        $this->assertDatabaseHas('treasury_changes', ['id' => $recent]);
    }

    public function test_nothing_goes_from_the_last_approval_on(): void
    {
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2031-01-01 10:00:00');
        $before = $this->aChangeOn('2027-03-01 09:59:59');
        $after = $this->aChangeOn('2027-03-01 10:00:01');

        app(HistoryRetentionInterface::class)->forgetOld();

        $this->assertDatabaseMissing('treasury_changes', ['id' => $before]);
        $this->assertDatabaseHas('treasury_changes', ['id' => $after]);
    }

    public function test_the_approval_that_counts_is_the_last_one(): void
    {
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approvedOn('2027-03-01 10:00:00');
        $between = $this->aChangeOn('2027-09-01 10:00:00');
        $this->travelTo('2031-01-01 10:00:00');
        app(HistoryRetentionInterface::class)->forgetOld();
        $this->assertDatabaseHas('treasury_changes', ['id' => $between]);

        $this->travelTo('2028-03-01 10:00:00');
        $this->approved($next);
        $this->travelTo('2031-01-01 10:00:00');
        app(HistoryRetentionInterface::class)->forgetOld();
        $this->assertDatabaseMissing('treasury_changes', ['id' => $between]);
    }

    public function test_nothing_goes_while_no_accounts_are_approved(): void
    {
        $this->travelTo('2031-01-01 10:00:00');
        $this->aChangeOn('2026-07-01 10:00:00');
        $this->closed($this->year);
        $changes = TreasuryChangeModel::query()->count();

        $this->assertSame(0, app(HistoryRetentionInterface::class)->forgetOld());
        $this->assertDatabaseCount('treasury_changes', $changes);
    }

    public function test_nothing_goes_when_the_period_is_off_or_cannot_be_read(): void
    {
        $this->approvedOn('2027-03-01 10:00:00');
        $old = $this->aChangeOn('2026-07-01 10:00:00');
        $this->travelTo('2031-01-01 10:00:00');

        foreach ([FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::InternalLogs), FakeRetentionPolicy::failing()] as $policy) {
            $this->keptFor($policy);
            $this->assertSame(0, app(HistoryRetentionInterface::class)->forgetOld());
            $this->assertSame(1, $policy->calls);
        }

        $this->assertDatabaseHas('treasury_changes', ['id' => $old]);
    }

    public function test_they_go_however_many_there_are_and_the_log_only_says_how_many(): void
    {
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2031-01-01 10:00:00');
        app(HistoryRetentionInterface::class)->forgetOld();
        foreach (array_chunk(range(1, HistoryRetention::BATCH + 1), 100) as $some) {
            DB::table('treasury_changes')->insert(array_map(fn (): array => $this->row('2026-07-01 10:00:00'), $some));
        }
        $log = Log::spy();

        $this->assertSame(HistoryRetention::BATCH + 1, app(HistoryRetentionInterface::class)->forgetOld());
        $log->shouldHaveReceived('info')->once()->with('Old changes of the treasury history deleted', ['changes' => HistoryRetention::BATCH + 1]);
        $this->assertSame(0, app(HistoryRetentionInterface::class)->forgetOld());
    }

    public function test_it_runs_every_night(): void
    {
        $event = array_find(app(Schedule::class)->events(), static fn (Event $event): bool => $event->description === 'treasury:history');

        $this->assertEquals(['15 5 * * *', app(TimezoneServiceInterface::class)->displayTimezone()], [$event?->expression, $event?->timezone]);
    }

    private function keptFor(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function approvedOn(string $at): void
    {
        $this->travelTo($at);
        $this->approved($this->year);
    }

    private function aChangeOn(string $at): string
    {
        $row = $this->row($at);
        DB::table('treasury_changes')->insert($row);

        return $row['id'];
    }

    /**
     * @return array{id: string, subject_type: string, subject_id: string, action: string, changes: string, created_at: string}
     */
    private function row(string $at): array
    {
        return ['id' => (string) Str::uuid7(), 'subject_type' => 'entry', 'subject_id' => (string) Str::uuid7(), 'action' => 'updated', 'changes' => '[]', 'created_at' => $at];
    }
}
