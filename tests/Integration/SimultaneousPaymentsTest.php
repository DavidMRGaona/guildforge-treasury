<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentNotice;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Treasury\Application\DTOs\PassStepDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\PassPhase;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Services\PaymentPass;
use Modules\Treasury\Infrastructure\Services\UsualCategories;
use Modules\Treasury\Jobs\PassPaymentsJob;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Throwable;

/**
 * Two at once with the same payment, on two connections of PostgreSQL: whoever comes second waits
 * before asking its source, so it never enters it again nor writes what is old by then
 */
final class SimultaneousPaymentsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /** @var array{bank: string, cash: string, unclassified: string} */
    private array $accounts;

    private FiscalYear $year;

    /** Whether what the second one asked for was not there any more */
    private bool $isGone = false;

    public function test_the_same_notice_twice_enters_it_once(): void
    {
        $this->atOnce(function (): void {
            $this->paid();
        }, first: $this->settle(...), second: $this->settle(...), then: function (): void {
            $this->assertCount(1, $this->entered());
            $this->assertDatabaseCount('treasury_payments', 1);
        });
    }

    public function test_a_notice_while_what_there_is_comes_in_enters_it_once(): void
    {
        $this->atOnce(function (): void {
            $this->paid();
        }, first: $this->settle(...), second: function (): void {
            app(PaymentSourcesInterface::class)->passAll();
            $source = TreasuryPaymentSourceModel::query()->sole();
            (new PassPaymentsJob($source->type, (int) $source->pass_started_at?->getTimestamp()))->handle(app(PaymentPass::class));
        }, then: function (): void {
            $this->assertCount(1, $this->entered());
        }, waitsFor: null);
    }

    public function test_an_annulment_and_a_change_end_as_its_source_says(): void
    {
        $this->atOnce(function (): void {
            $this->paid();
            $this->settle();
            // Both are announced: the change is dealt with last, when the payment is not there any more
            InMemoryPaymentSource::remove(self::FEE);
            $this->announce(PaymentNotice::Withdrawn);
            $this->announce(PaymentNotice::Changed);
        }, first: $this->settle(...), second: $this->settle(...), then: function (): void {
            $this->assertSame([], $this->entered());
            $this->assertSame('annulled', TreasuryPaymentModel::query()->sole()->state);
        });
    }

    public function test_a_change_by_hand_waits_for_the_source_and_is_told(): void
    {
        $read = '';

        $this->atOnce(function () use (&$read): void {
            $this->paid();
            $this->settle();
            $read = (string) app(EntryRepositoryInterface::class)->find($this->theEntry()->id)?->fingerprint();
            $this->paid(2_000);
        }, first: $this->settle(...), second: function () use (&$read): void {
            app(EntryServiceInterface::class)->update(
                $this->theEntry()->id,
                $this->entryData(accountId: $this->accounts['cash'], categoryId: $this->usual('Donaciones')),
                $read,
                null,
            );
        }, then: function (): void {
            $this->assertSame([2_000, 'Banco'], [$this->entered()[0][1], $this->entered()[0][2]]);
        }, refused: EntryRefusal::ChangedMeanwhile, waitsFor: 'treasury_entries');
    }

    /**
     * The entry first and what hangs from it after, as whoever writes its vouchers does: the other
     * way round, each would wait for the other for ever
     */
    public function test_deleting_a_year_waits_for_the_vouchers_of_its_entries_before_touching_any(): void
    {
        $vouchers = app(VoucherServiceInterface::class);

        $this->atOnce(function () use ($vouchers): void {
            $this->paid();
            $this->settle();
            $vouchers->save($this->theEntry()->id, new VoucherList([new Voucher(null, 'https://example.org/borrador')]), (new VoucherList)->fingerprint(), null);
        }, first: function () use ($vouchers): void {
            $read = $vouchers->of($this->theEntry()->id);
            $vouchers->save($this->theEntry()->id, new VoucherList([new Voucher($read->vouchers[0]->id, 'https://example.org/recibo')]), $read->fingerprint(), null);
        }, second: function (): void {
            app(FiscalYearServiceInterface::class)->delete($this->year->id, null);
        }, then: function (): void {
            $this->assertSame([], $this->entered());
            // Nor lost what somebody attached meanwhile: it waits with its payment
            $this->assertDatabaseCount('treasury_vouchers', 1);
            $this->assertDatabaseHas('treasury_vouchers', ['url' => 'https://example.org/recibo', 'entry_id' => null]);
            $this->assertDatabaseMissing('treasury_vouchers', ['payment_id' => null]);
            $this->assertContains(['field' => 'vouchers_waiting', 'name' => null, 'from' => null, 'to' => '1'], TreasuryChangeModel::query()->where('action', 'taken_out')->sole()->changes);
        }, waitsFor: 'treasury_entries');
    }

    /**
     * Its source changes it while somebody attaches something to it: what they attached waits with it
     */
    public function test_what_somebody_attaches_while_it_leaves_the_ledger_waits_with_it(): void
    {
        $this->atOnce(function (): void {
            $this->paid();
            $this->settle();
            $this->paid(100_000_000);
        }, first: $this->attach(...), second: $this->settle(...), then: function (): void {
            $this->assertSame([], $this->entered());
            $this->assertDatabaseHas('treasury_vouchers', ['url' => 'https://example.org/recibo', 'entry_id' => null, 'payment_id' => TreasuryPaymentModel::query()->sole()->id]);
        }, waitsFor: 'treasury_entries');
    }

    public function test_nothing_is_attached_to_one_that_has_just_left_the_ledger(): void
    {
        $id = '';

        $this->atOnce(function () use (&$id): void {
            $this->paid();
            $this->settle();
            $id = $this->theEntry()->id;
            $this->paid(100_000_000);
        }, first: $this->settle(...), second: function () use (&$id): void {
            try {
                $this->attach($id);
            } catch (EntryNotFoundException) {
                $this->isGone = true;
            }
        }, then: function (): void {
            $this->assertTrue($this->isGone);
            $this->assertDatabaseCount('treasury_vouchers', 0);
        }, waitsFor: 'treasury_entries');
    }

    /**
     * It marks many payments at once, which whoever deletes a year changes one by one
     */
    public function test_a_pass_waits_for_a_year_being_deleted_before_marking_any_payment(): void
    {
        $this->atOnce(function (): void {
            $this->paid();
            $this->settle();
        }, first: function (): void {
            app(FiscalYearServiceInterface::class)->delete($this->year->id, null);
        }, second: function (): void {
            $source = TreasuryPaymentSourceModel::query()->sole();
            // Nothing to settle: only the marks are left to write
            app(PaymentPass::class)->run($source->type, (int) $source->pass_started_at?->getTimestamp(), new PassStepDTO(PassPhase::History));
        }, then: function (): void {
            $this->assertSame([], $this->entered());
        }, waitsFor: 'treasury_locks');
    }

    /**
     * What the first one does is not saved yet when the second one tries, which waits; once it is, the
     * second one tries again
     *
     * @param  string|null  $waitsFor  the table whose rows the second one waits for, or none when it goes on without waiting
     */
    private function atOnce(Closure $before, Closure $first, Closure $second, Closure $then, ?EntryRefusal $refused = null, ?string $waitsFor = 'treasury_payments'): void
    {
        $this->onTwoConnections(function (string $other) use ($before, $first, $second, $then, $refused, $waitsFor): void {
            $this->travelTo('2026-06-15 10:00:00');
            Queue::fake();
            InMemoryPaymentSource::install($this->app);
            $this->accounts = $this->accountsOnTwoConnections();
            $this->year = $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accounts, 0)));
            $this->followPayments();
            // Undone with the test's own transaction: created again, it would hold the whole treasury meanwhile
            app(UsualCategories::class)->create();
            $before();

            $one = DB::getDefaultConnection();
            DB::beginTransaction();
            $first();

            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");

            if ($waitsFor === null) {
                // It goes on without the one it cannot look at
                $second();
                $this->assertSame([], $this->entered());
            } else {
                $this->assertThrows($second, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), $waitsFor));
            }

            DB::connection($one)->commit();

            if ($refused instanceof EntryRefusal) {
                $this->assertThrows($second, static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === $refused);
            } else {
                $second();
            }

            $then();
        });
    }

    private function attach(?string $entryId = null): void
    {
        app(VoucherServiceInterface::class)->save($entryId ?? $this->theEntry()->id, new VoucherList([new Voucher(null, 'https://example.org/recibo')]), (new VoucherList)->fingerprint(), null);
    }

    private function settle(): void
    {
        app(PaymentFollowerInterface::class)->settle(InMemoryPaymentSource::TYPE, self::FEE);
    }
}
