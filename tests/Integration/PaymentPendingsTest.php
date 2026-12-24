<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentNotice;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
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

        $this->assertSame(10_000, $this->leftOf($this->pending));
    }

    private function link(): void
    {
        $entry = app(EntryRepositoryInterface::class)->find($this->theEntry()->id);
        app(EntryServiceInterface::class)->settlePending($this->pending, [$this->theEntry()->id => $entry?->fingerprint() ?? ''], null);
    }
}
