<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use Closure;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Modules\Treasury\Application\DTOs\PassStepDTO;
use Modules\Treasury\Application\DTOs\PaymentSourceDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Domain\Enums\PassPhase;
use Modules\Treasury\Domain\Enums\PaymentRefusal;
use Modules\Treasury\Domain\Exceptions\PaymentRefusedException;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Services\PaymentPass;
use Modules\Treasury\Jobs\PassPaymentsJob;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\PagedPaymentSource;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Throwable;

/**
 * Nothing comes in until somebody asks for it; then what there is does, once, and every pass puts
 * right what no notice told
 */
final class PaymentSourcesTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /** @var array{bank: string, cash: string, unclassified: string} */
    private array $accounts;

    private PaymentSourcesInterface $sources;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        InMemoryPaymentSource::install($this->app);
        $this->sources = app(PaymentSourcesInterface::class);
        $this->accounts = $this->accountsForPayments();
    }

    public function test_it_asks_for_a_year_and_for_the_account_of_the_rest(): void
    {
        $type = InMemoryPaymentSource::TYPE;
        $this->assertSame(PaymentRefusal::SourceUnknown, $this->sources->refusal('memberships.other'));
        $this->assertSame(PaymentRefusal::NotStarted, $this->sources->refusal($type));

        $this->start();
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], null));
        $this->assertRefused(PaymentRefusal::NoUnclassifiedAccount, fn () => $this->sources->activate($type, null));

        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $this->accounts['unclassified']));
        $this->sources->activate($type, null);
        $this->assertRefused(PaymentRefusal::SourceActive, fn () => $this->sources->activate($type, null));
    }

    public function test_nothing_comes_in_before_it_is_asked_for(): void
    {
        $this->start();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->sources->passAll();

        $this->assertSame([], $this->entered());
        $this->assertDatabaseCount('treasury_payment_notices', 0);
        $this->assertFalse($this->source()->isActive);
    }

    public function test_it_says_first_what_will_come_in(): void
    {
        $this->start();
        $this->paid(on: '2025-12-31', id: 'a');
        $this->paid(3_000, id: 'b');
        $this->paid(2_000, method: PaymentMethod::Cash, id: 'c');
        $this->paid(1_000, id: 'd');
        $this->paid(on: '2026-07-01', id: 'e');
        $this->paid(0, id: 'f');

        $preview = $this->sources->preview(InMemoryPaymentSource::TYPE);

        $this->assertSame([3, 6_000, 1, 1, true], [$preview->count, $preview->total->cents, $preview->waiting, $preview->rejected, $preview->isWhole]);
        $this->assertSame([2, 4_000], [$preview->accounts[$this->accounts['bank']]['count'], $preview->accounts[$this->accounts['bank']]['total']->cents]);
        $this->assertSame(1, $preview->accounts[$this->accounts['cash']]['count']);
        $this->assertSame([], $this->entered());
    }

    public function test_what_there_is_comes_in_from_the_first_year_and_again_changes_nothing(): void
    {
        $this->start();
        $this->paid(on: '2025-12-31', id: 'before');

        for ($number = 1; $number <= PaymentPass::PER_STEP + 5; $number++) {
            $this->paid($number, id: sprintf('fee-%03d', $number));
        }

        $this->followPayments();
        $this->assertCount(PaymentPass::PER_STEP + 5, $this->entered());
        $written = TreasuryEntryModel::query()->orderBy('id')->pluck('updated_at', 'id')->all();

        $this->travel(1)->days();
        $this->sources->passAll();
        $this->assertEquals($written, TreasuryEntryModel::query()->orderBy('id')->pluck('updated_at', 'id')->all());
        $this->assertDatabaseCount('treasury_payments', PaymentPass::PER_STEP + 5);
        $this->assertSame(PaymentReadOutcome::Read, $this->source()->outcome);
        $this->assertFalse($this->source()->isPassing);
    }

    public function test_a_pass_finds_what_no_notice_told(): void
    {
        $this->start();
        $this->paid(id: 'changed');
        $this->paid(id: 'gone');
        $this->paid(id: 'moved');
        $this->followPayments();

        $this->travel(1)->days();
        $this->paid(5_000, id: 'changed');
        InMemoryPaymentSource::remove('gone');
        // Before the first day asked for, so the history does not return it although it is there
        $this->paid(on: '2025-12-31', id: 'moved');
        $this->paid(id: 'new');
        $this->sources->passAll();

        $this->assertSame([5_000, 3_000, 3_000], array_column($this->entered(), 1));
        $this->assertNotNull($this->payment('gone')?->unavailable_since);
        $this->assertSame('before_start', $this->payment('moved')?->state);
    }

    public function test_a_history_that_cannot_be_read_takes_nothing_for_gone(): void
    {
        $this->start();
        $this->paid();
        $this->followPayments();

        $this->travel(1)->days();
        InMemoryPaymentSource::remove(self::FEE);
        InMemoryPaymentSource::breakDown();
        $this->sources->passAll();

        $this->assertNull($this->payment()?->unavailable_since);
        $this->assertSame(PaymentReadOutcome::Failed, $this->source()->outcome);
    }

    public function test_what_cannot_be_read_is_told_and_never_taken_for_gone(): void
    {
        $this->start();
        $this->paid(id: 'kept');
        $this->followPayments();

        $this->travel(1)->days();
        $this->paid(0, id: 'kept');
        $this->sources->passAll();

        $this->assertCount(1, $this->entered());
        $this->assertNull($this->payment('kept')?->unavailable_since);
        $this->assertSame([['kept'], 1], [$this->source()->rejectedIds, $this->source()->rejectedCount]);
    }

    public function test_a_source_whose_module_is_off_keeps_its_name_and_what_it_brought(): void
    {
        $this->start();
        TreasuryPaymentSourceModel::query()->create(['type' => 'memberships.fee', 'label' => 'Cuotas de socios']);
        $this->sources->passAll();

        $off = array_find($this->sources->all(), static fn (PaymentSourceDTO $source): bool => $source->type === 'memberships.fee');
        $this->assertSame(['Cuotas de socios', false, true, PaymentReadOutcome::Missing], [$off?->label, $off?->isOffered, $off?->isActive, $off?->outcome]);
    }

    public function test_a_pass_that_starts_later_takes_the_place_of_another(): void
    {
        $this->start();
        $this->followPayments();
        Queue::fake();
        $this->sources->passAll();
        $first = now()->getTimestamp();
        $this->travel(5)->seconds();
        $this->sources->passAll();

        $pass = app(PaymentPass::class);
        $this->assertNull($pass->run(InMemoryPaymentSource::TYPE, $first, new PassStepDTO));
        $this->assertSame(PassPhase::History, $pass->run(InMemoryPaymentSource::TYPE, now()->getTimestamp(), new PassStepDTO)?->phase);
        $this->assertTrue($this->source()->isPassing);
        Queue::assertPushed(PassPaymentsJob::class, 2);
    }

    public function test_one_cut_short_says_so_and_keeps_when_the_last_one_ended(): void
    {
        $this->start();
        $this->followPayments();
        $ended = $this->source()->passedAt;
        Queue::fake();
        $this->travel(1)->days();
        $this->sources->passAll();
        $this->assertTrue($this->source()->isPassing);

        $this->travel(31)->minutes();
        $this->assertFalse($this->source()->isPassing);
        $this->assertSame(PaymentReadOutcome::Failed, $this->source()->outcome);
        $this->assertEquals($ended, $this->source()->passedAt);
    }

    public function test_what_is_left_goes_on_in_another_job_and_repeating_one_counts_nothing_twice(): void
    {
        $this->start();

        for ($number = 1; $number <= PaymentPass::PER_STEP + 5; $number++) {
            $this->paid($number, id: sprintf('fee-%03d', $number));
        }
        $this->paid(0, id: 'fee-000');
        $this->paid(0, id: 'fee-999');

        Queue::fake();
        $this->followPayments();
        $jobs = 0;

        while (($job = Queue::pushed(PassPaymentsJob::class)->get($jobs)) instanceof PassPaymentsJob) {
            // Each step in a job of its own, and each job run twice, as one the worker tries again
            $one = new PassPaymentsJob($job->sourceType, $job->startedAt, $job->step, 0.0);
            app()->call($one->handle(...));
            $pass = app(PaymentPass::class);

            if ($this->source()->isPassing) {
                $pass->run($job->sourceType, $job->startedAt, $job->step);
            }
            $jobs++;
        }

        $this->assertGreaterThan(2, $jobs);
        $this->assertCount(PaymentPass::PER_STEP + 5, $this->entered());
        $this->assertSame([['fee-000', 'fee-999'], 2], [$this->source()->rejectedIds, $this->source()->rejectedCount]);
        $this->assertSame(PaymentReadOutcome::Read, $this->source()->outcome);
    }

    public function test_an_empty_page_with_another_after_it_is_not_the_end(): void
    {
        app(PaymentSourceRegistryInterface::class)->register(PagedPaymentSource::class);
        PagedPaymentSource::$payment = new PaymentDTO(self::FEE, 3_000, '2026-03-10', PaymentMethod::Cash, 'Cuota 2026');
        PagedPaymentSource::$asked = [];
        $this->start();
        $this->sources->activate(PagedPaymentSource::TYPE, null);

        $this->assertSame([null, 'second'], PagedPaymentSource::$asked);
        $this->assertCount(1, $this->entered());
    }

    public function test_a_history_that_never_ends_is_left_and_takes_nothing_for_gone(): void
    {
        $this->start();
        $this->paid();
        $this->followPayments();
        Queue::fake();
        $this->travel(1)->days();
        InMemoryPaymentSource::remove(self::FEE);
        $this->sources->passAll();

        $this->assertNull(app(PaymentPass::class)->run(InMemoryPaymentSource::TYPE, now()->getTimestamp(), new PassStepDTO(PassPhase::History, null, PaymentPass::MAX_PAGES)));
        $this->assertSame(PaymentReadOutcome::Failed, $this->source()->outcome);
        $this->assertNull($this->payment()?->unavailable_since);
    }

    public function test_what_waits_is_gone_through_in_one_order_whatever_its_ids(): void
    {
        $this->start();
        $this->followPayments();

        // Bytes put every «B» before any «a», and the collation of a database may not
        for ($number = 0; $number < PaymentPass::PER_STEP; $number++) {
            foreach ([sprintf('a%03d', $number), sprintf('B%03d', $number)] as $id) {
                $this->paid(on: '2026-06-16', id: $id);
                $this->announce(PaymentNotice::Recorded, $id);
            }
        }
        $this->assertSame([], $this->entered());

        // Their day comes, and the pass only looks at what waits
        $this->travel(1)->days();
        Queue::fake();
        $this->sources->passAll();
        $step = new PassStepDTO;

        while ($step instanceof PassStepDTO && $step->phase === PassPhase::Pending) {
            $step = app(PaymentPass::class)->run(InMemoryPaymentSource::TYPE, now()->getTimestamp(), $step);
        }

        $this->assertCount(2 * PaymentPass::PER_STEP, $this->entered());
    }

    public function test_it_passes_every_night(): void
    {
        $event = array_find(app(Schedule::class)->events(), static fn (ScheduledEvent $event): bool => $event->description === 'treasury:payments');

        $this->assertSame('30 4 * * *', $event?->expression);
    }

    public function test_the_ledger_never_depends_on_a_source(): void
    {
        $this->assertNull(app(PaymentReaderInterface::class)->payment('memberships.fee', self::FEE)->payment);
        $this->start();
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->anEntry(accountId: $this->accounts['bank']);

        $this->assertDatabaseCount('treasury_entries', 1);
        $this->assertDatabaseCount('treasury_payments', 0);
    }

    private function start(): void
    {
        $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accounts, 0)));
    }

    private function source(): PaymentSourceDTO
    {
        return $this->sources->all()[0];
    }

    private function assertRefused(PaymentRefusal $reason, Closure $ask): void
    {
        $this->assertThrows($ask, static fn (Throwable $e): bool => $e instanceof PaymentRefusedException && $e->reason === $reason);
    }
}
