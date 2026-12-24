<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentNotice;
use Closure;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * A fee of one year paid in the next settles what was pending, and goes on doing so whatever its
 * source says of it later
 */
final class PaymentPendingsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $before;

    private FiscalYear $now;

    private string $pending;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        InMemoryPaymentSource::install($this->app);
        $this->before = $this->firstYear('2025-01-01', $this->opening(array_fill_keys($this->accountsForPayments(), 0)));
        $this->now = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->pending = $this->aPending($this->before, PendingDirection::Receivable, 10_000, 'Cuotas de 2025', $this->usual('Cuotas de asociados'))->id;
        $this->followPayments();
        $this->paid(3_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Recorded);
    }

    public function test_it_is_linked_by_hand_and_follows_its_amount(): void
    {
        $this->link();
        $this->assertSame([7_000, 3_000], [$this->leftOf($this->pending), $this->theEntry()->settled_cents]);

        $this->paid(4_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame([6_000, 4_000], [$this->leftOf($this->pending), $this->theEntry()->settled_cents]);

        // Only told otherwise: it settles what it did
        $this->paid(4_000, '2026-01-10', concept: 'Cuota de 2025');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame(6_000, $this->leftOf($this->pending));

        $this->annulAtItsSource();
        $this->assertSame(10_000, $this->leftOf($this->pending));
    }

    public function test_it_settles_nothing_once_it_was_paid_in_the_year_itself(): void
    {
        $this->link();

        $this->paid(3_000, '2025-12-30', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([10_000, 0, $this->before->id], [$this->leftOf($this->pending), $this->theEntry()->settled_cents, $this->theEntry()->fiscal_year_id]);
        $this->assertNull($this->theEntry()->settles_pending_id);
    }

    public function test_it_never_settles_more_than_there_is(): void
    {
        $this->link();
        $this->anEntry(EntryKind::Income, 6_000, '2026-02-01', settles: $this->pending);

        $this->paid(5_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([0, 4_000], [$this->leftOf($this->pending), $this->theEntry()->settled_cents]);
    }

    public function test_corrected_once_its_year_is_approved_the_new_one_settles_it(): void
    {
        $this->link();
        $this->travelTo('2027-06-15 10:00:00');
        $this->approved($this->before);
        $this->approved($this->now);
        app(FiscalYearServiceInterface::class)->openNext(null);

        $this->paid(2_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([[3_000, 3_000], [-3_000, -3_000], [2_000, 2_000]], TreasuryEntryModel::query()->orderBy('id')->get()->map(static fn (TreasuryEntryModel $entry): array => [$entry->effect_cents, $entry->settled_cents])->all());
        $this->assertSame(8_000, $this->leftOf($this->pending));

        $this->annulAtItsSource();
        $this->assertSame(10_000, $this->leftOf($this->pending));
    }

    public function test_the_year_it_is_in_is_deleted_and_opened_again(): void
    {
        $this->link();

        app(FiscalYearServiceInterface::class)->delete($this->now->id, null);
        $this->assertSame([10_000, []], [$this->leftOf($this->pending), $this->entered()]);

        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->assertSettles(3_000);
        // It is said by its entry again: taken off by hand, it does not come back
        $this->assertDatabaseHas('treasury_payments', ['settled_pending_id' => null]);
    }

    /**
     * @return array<string, array{Closure(self): void}> out of the ledger, and back as it was
     */
    public static function absences(): array
    {
        return [
            'annulled by mistake' => [static function (self $test): void {
                $test->annulAtItsSource();
            }],
            'of a day to come' => [static function (self $test): void {
                $test->paid(3_000, '2026-12-01', concept: 'Cuota 2025');
                $test->announce(PaymentNotice::Changed);
            }],
            'past the cap' => [static function (self $test): void {
                $test->paid(Entry::MAX_CENTS + 1, '2026-01-10', concept: 'Cuota 2025');
                $test->announce(PaymentNotice::Changed);
            }],
        ];
    }

    /**
     * @param  Closure(self): void  $leave
     */
    #[DataProvider('absences')]
    public function test_out_of_the_ledger_and_back_it_settles_what_it_did(Closure $leave): void
    {
        $this->link();
        $leave($this);
        $this->assertSame([10_000, []], [$this->leftOf($this->pending), $this->entered()]);

        $this->paid(3_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Changed);

        $this->assertSettles(3_000);
    }

    public function test_back_it_settles_no_more_than_there_is_by_then(): void
    {
        $this->link();
        $this->annulAtItsSource();
        $this->anEntry(EntryKind::Income, 8_000, '2026-02-01', settles: $this->pending);

        $this->paid(3_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Recorded);
        $this->assertSettles(2_000);
    }

    public function test_back_it_settles_nothing_that_says_the_opposite_by_then(): void
    {
        $this->link();
        $this->annulAtItsSource();
        TreasuryPendingModel::query()->whereKey($this->pending)->update(['direction' => PendingDirection::Payable->value]);

        $this->paid(3_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame([3_000, null], [$this->theEntry()->amount_cents, $this->theEntry()->settles_pending_id]);
        $this->assertSame(10_000, $this->leftOf($this->pending));
    }

    public function test_back_once_its_year_is_approved_the_new_one_settles_it_too(): void
    {
        $this->link();
        $this->travelTo('2027-06-15 10:00:00');
        $this->approved($this->before);
        $this->approved($this->now);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->annulAtItsSource();
        $this->assertSame(10_000, $this->leftOf($this->pending));

        $this->paid(3_000, '2026-01-10', concept: 'Cuota 2025');
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame(7_000, $this->leftOf($this->pending));
        $this->assertSame(0, TreasuryEntryModel::query()->get()->sum(static fn (TreasuryEntryModel $entry): int => $entry->effect_cents - $entry->settled_cents));
    }

    private function assertSettles(int $cents): void
    {
        $entry = $this->theEntry();
        $this->assertSame([$this->pending, $cents], [$entry->settles_pending_id, $entry->settled_cents]);
    }

    private function link(): void
    {
        app(EntryServiceInterface::class)->settlePending($this->pending, [$this->theEntry()->id => Money::fromCents(3_000)], null);
    }
}
