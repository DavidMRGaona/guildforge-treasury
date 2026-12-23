<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentNotice;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Jobs\PassPaymentsJob;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Services\PaymentPass;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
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
            // The pass goes on without the one it cannot look at, and says so
            app(PaymentSourcesInterface::class)->passAll();
            $source = TreasuryPaymentSourceModel::query()->sole();
            (new PassPaymentsJob($source->type, (int) $source->pass_started_at?->getTimestamp()))->handle(app(PaymentPass::class));
        }, then: function (): void {
            $this->assertCount(1, $this->entered());
        }, isTold: false);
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
        }, refused: EntryRefusal::ChangedMeanwhile);
    }

    /**
     * What the first one does is not saved yet when the second one tries, which waits; once it is, the
     * second one tries again
     *
     * @param  bool  $isTold  the wait is seen as such, rather than dealt with by the second one
     */
    private function atOnce(Closure $before, Closure $first, Closure $second, Closure $then, bool $isTold = true, ?EntryRefusal $refused = null): void
    {
        $this->onTwoConnections(function (string $other) use ($before, $first, $second, $then, $isTold, $refused): void {
            $this->travelTo('2026-06-15 10:00:00');
            Queue::fake();
            InMemoryPaymentSource::install($this->app);
            $this->accounts = ['bank' => $this->anAccount()->id, 'cash' => $this->anAccount('Caja', AccountType::Cash)->id, 'unclassified' => $this->anAccount('Por clasificar')->id];
            $this->settingsWith(new TreasurySettings(StartMonth::of(1), ['transfer' => $this->accounts['bank'], 'cash' => $this->accounts['cash']], $this->accounts['unclassified']));
            $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accounts, 0)));
            $this->followPayments();
            $before();

            $one = DB::getDefaultConnection();
            DB::beginTransaction();
            $first();

            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");

            if ($isTold) {
                $this->assertThrows($second, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03');
            } else {
                $second();
                $this->assertSame([], $this->entered());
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

    /**
     * The row of the module, which the core writes them through, is undone with the test's own transaction
     */
    private function settingsWith(TreasurySettings $settings): void
    {
        $this->app->instance(TreasurySettingsInterface::class, new class($settings) implements TreasurySettingsInterface
        {
            public function __construct(private readonly TreasurySettings $settings) {}

            public function current(): TreasurySettings
            {
                return $this->settings;
            }

            public function canChangeStartMonth(): bool
            {
                return false;
            }

            public function save(TreasurySettings $settings, TreasurySettings $read): void {}
        });
    }

    private function settle(): void
    {
        app(PaymentFollowerInterface::class)->settle(InMemoryPaymentSource::TYPE, self::FEE);
    }
}
