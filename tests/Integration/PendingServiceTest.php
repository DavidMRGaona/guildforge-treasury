<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Application\DTOs\WriteOffDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingRefusal;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\Exceptions\PendingRefusedException;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

final class PendingServiceTest extends ModuleTestCase
{
    use CreatesTreasury;
    use LazilyRefreshDatabase;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_a_year_leaves_something_pending_and_its_history_tells_it(): void
    {
        $year = $this->firstYear('2025-01-01');
        $actor = UserModel::factory()->create()->id;
        $activity = $this->anActivity();
        $grant = $this->aGrant($activity->id);

        $pending = $this->service()->create($year->id, $this->pendingData(activityId: $activity->id, grantId: $grant->id), $actor);
        $this->service()->update($pending->id, $this->pendingData(cents: 9_500), $pending->fingerprint(), $actor);
        $this->service()->delete($pending->id, $this->read($pending->id), $actor);

        $this->assertDatabaseCount('treasury_pendings', 0);
        $this->assertSame([
            ['created', $actor, []],
            ['updated', $actor, ['amount: 9000 → 9500', 'activity: Jornadas 2026 → -', 'grant: Ayuntamiento · 2026/14 → -']],
            ['deleted', $actor, ['pending_kind: payable → -', 'concept: Luz de diciembre → -', 'amount: 9500 → -', 'category: Suministros → -']],
        ], $this->history(ChangeSubject::Pending, $pending->id));
    }

    /**
     * @return array<string, array{Closure(self): PendingDataDTO, PendingRefusal}>
     */
    public static function refused(): array
    {
        return [
            'income to be paid' => [static fn (self $test): PendingDataDTO => $test->pendingData(categoryId: $test->usual('Donaciones')), PendingRefusal::CategoryUnavailable],
            'a category switched off' => [static fn (self $test): PendingDataDTO => $test->pendingData(categoryId: $test->aCategory('Vieja', isActive: false)->id), PendingRefusal::CategoryUnavailable],
            'what is to come of a grant' => [static fn (self $test): PendingDataDTO => $test->pendingData(PendingDirection::Receivable, categoryId: $test->usual('Subvenciones de la actividad')), PendingRefusal::GrantsCategory],
            'what is given back of a grant' => [static fn (self $test): PendingDataDTO => $test->pendingData(categoryId: $test->usual('Reintegro de subvenciones')), PendingRefusal::RepaidGrantsCategory],
            'an archived activity' => [static fn (self $test): PendingDataDTO => $test->pendingData(activityId: $test->anArchivedActivity()), PendingRefusal::ActivityUnavailable],
            'a grant that takes no more expenses' => [static fn (self $test): PendingDataDTO => $test->pendingData(grantId: $test->aGrant(status: GrantStatus::Justified)->id), PendingRefusal::GrantUnavailable],
        ];
    }

    /**
     * @param  Closure(self): PendingDataDTO  $data
     */
    #[DataProvider('refused')]
    public function test_it_counts_where_it_can(Closure $data, PendingRefusal $reason): void
    {
        $year = $this->firstYear('2025-01-01');
        $data = $data($this);

        $this->assertRefused($reason, fn () => $this->service()->create($year->id, $data, null));
    }

    public function test_it_changes_only_while_its_year_is_open_and_stays_when_it_is_reopened(): void
    {
        $year = $this->firstYear('2025-01-01');
        $pending = $this->aPending($year);
        $this->closed($year);

        $this->assertRefused(PendingRefusal::YearNotOpen, fn () => $this->aPending($year));
        $this->assertRefused(PendingRefusal::YearNotOpen, fn () => $this->service()->update($pending->id, $this->pendingData(), $pending->fingerprint(), null));
        $this->assertRefused(PendingRefusal::YearNotOpen, fn () => $this->service()->delete($pending->id, $pending->fingerprint(), null));

        $this->reopenYear($year->id);
        $this->service()->update($pending->id, $this->pendingData(cents: 1_000), $pending->fingerprint(), null);

        $this->assertSame(1_000, $this->leftOf($pending->id));
        $this->assertRefused(PendingRefusal::ChangedMeanwhile, fn () => $this->service()->delete($pending->id, $pending->fingerprint(), null));
    }

    public function test_another_grant_of_the_same_name_may_pay_for_it_instead(): void
    {
        [$year] = $this->twoYears();
        [$one, $other] = [$this->aGrant(), $this->aGrant()];
        $pending = $this->aPending($year, grantId: $one->id);

        $this->service()->update($pending->id, $this->pendingData(grantId: $other->id), $this->read($pending->id), null);

        $this->assertSame($other->id, TreasuryPendingModel::query()->findOrFail($pending->id)->grant_id);
        $this->assertSame(['grant: Ayuntamiento · 2026/14 (1) → Ayuntamiento · 2026/14 (2)'], $this->history(ChangeSubject::Pending, $pending->id)[1][2]);
    }

    public function test_what_was_settled_of_it_holds(): void
    {
        [$year] = $this->twoYears();
        $pending = $this->aPending($year);
        $entry = $this->anEntry(cents: 4_000, on: '2026-02-01', settles: $pending->id);
        $read = $pending->fingerprint();

        $this->assertRefused(PendingRefusal::SettledMore, fn () => $this->service()->update($pending->id, $this->pendingData(cents: 3_999), $read, null));
        $this->assertRefused(PendingRefusal::InUse, fn () => $this->service()->update($pending->id, $this->pendingData(PendingDirection::Receivable), $read, null));
        $this->assertRefused(PendingRefusal::InUse, fn () => $this->service()->delete($pending->id, $read, null));

        $this->service()->update($pending->id, $this->pendingData(cents: 4_000), $read, null);
        $this->assertSame(0, $this->leftOf($pending->id));

        $this->deleteEntry($entry->id);
        $this->service()->delete($pending->id, $this->read($pending->id), null);
        $this->assertDatabaseCount('treasury_pendings', 0);
    }

    public function test_what_will_never_be_collected_is_given_up_in_a_later_open_year(): void
    {
        [$year, $next] = $this->twoYears();
        $pending = $this->aPending($year, PendingDirection::Receivable, 12_000, 'Cuotas de 2025');
        $this->anEntry(EntryKind::Income, 10_000, '2026-02-01', settles: $pending->id);
        $actor = UserModel::factory()->create()->id;

        $this->assertSame([$next->id], array_column($this->service()->writeOffYears($pending->id), 'id'));
        $this->assertRefused(PendingRefusal::WriteOffYear, fn () => $this->writeOff($pending->id, $year));
        $this->assertRefused(PendingRefusal::CategoryUnavailable, fn () => $this->writeOff($pending->id, $next, 'Donaciones'));
        $this->assertRefused(PendingRefusal::ChangedMeanwhile, fn () => $this->service()->writeOff($pending->id, new WriteOffDataDTO($next->id, $this->usual('Otros gastos'), 'Nada'), Money::fromCents(12_000), null));

        $writeOff = $this->writeOff($pending->id, $next, actorId: $actor);

        $this->assertSame([2_000, 0], [$writeOff->amount->cents, $this->leftOf($pending->id)]);
        $this->assertRefused(PendingRefusal::NothingLeft, fn () => $this->writeOff($pending->id, $next));
        $this->assertRefused(PendingRefusal::InUse, fn () => $this->service()->delete($pending->id, $pending->fingerprint(), null));

        $this->service()->undoWriteOff($writeOff->id, $actor);

        $this->assertSame(2_000, $this->leftOf($pending->id));
        $this->assertSame([
            ['written_off', $actor, ['fiscal_year: - → 2026', 'category: - → Otros gastos', 'amount: - → 2000', 'reason: - → No contestan']],
            ['write_off_undone', $actor, ['fiscal_year: 2026 → -', 'category: Otros gastos → -', 'amount: 2000 → -', 'reason: No contestan → -']],
        ], array_slice($this->history(ChangeSubject::Pending, $pending->id), 1));
    }

    public function test_what_was_given_up_in_a_closed_year_stays_so(): void
    {
        $year = $this->firstYear('2025-01-01', $this->opening([$this->anAccount()->id => 10_000], pendings: [$this->pending(PendingDirection::Payable, 'Imprenta', 5_000)]));
        $pending = TreasuryPendingModel::query()->sole();
        $writeOff = $this->writeOff($pending->id, $year, 'Otros ingresos');
        $this->closed($year);

        $this->assertRefused(PendingRefusal::YearNotOpen, fn () => $this->service()->undoWriteOff($writeOff->id, null));
    }

    public function test_one_of_the_opening_is_corrected_there_and_never_below_what_was_settled(): void
    {
        $account = $this->anAccount()->id;
        $this->firstYear('2026-01-01', $this->opening([$account => 10_000], pendings: [$this->pending(PendingDirection::Payable, 'Imprenta', 5_000)]));
        $id = TreasuryPendingModel::query()->sole()->id;
        $this->anEntry(cents: 2_000, settles: $id);

        $this->assertRefused(PendingRefusal::OfOpening, fn () => $this->service()->delete($id, $this->read($id), null));

        foreach ([[], [$this->pending(PendingDirection::Payable, 'Imprenta', 1_999, $id)], [$this->pending(PendingDirection::Receivable, 'Imprenta', 5_000, $id)]] as $pendings) {
            $this->assertThrows(
                fn () => $this->correct($this->opening([$account => 10_000], pendings: $pendings)),
                static fn (Throwable $e): bool => $e instanceof OpeningRefusedException && $e->reason === OpeningRefusal::PendingInUse,
            );
        }

        $this->correct($this->opening([$account => 10_000], pendings: [$this->pending(PendingDirection::Payable, 'Imprenta de carteles', 2_000, $id)]));
        $this->assertSame(0, $this->leftOf($id));
    }

    public function test_what_it_names_is_not_deleted_from_under_it(): void
    {
        [$year, $next] = $this->twoYears();
        $activity = $this->anActivity();
        $grant = $this->aGrant($activity->id);
        $category = $this->aCategory('Luz', ModelLine::OtherCosts);
        $this->aPending($year, categoryId: $category->id, activityId: $activity->id);
        $this->aPending($year, categoryId: $category->id, grantId: $grant->id);

        $this->assertSame(CategoryRefusal::HasPendings, app(CategoryServiceInterface::class)->deletionRefusal($category->id));
        $this->assertSame(GrantRefusal::HasPendings, app(GrantServiceInterface::class)->deletionRefusal($grant->id));
        $this->assertThrows(
            fn () => $this->editGrant($grant->id, $this->grantData($activity->id, GrantStatus::Rejected)),
            static fn (Throwable $e): bool => $e instanceof GrantRefusedException && $e->reason === GrantRefusal::HasPendings,
        );

        $this->aPending($next, activityId: $other = $this->anActivity('Torneo')->id);
        $this->assertSame(ActivityRefusal::HasPendings, app(ActivityServiceInterface::class)->deletionRefusal($other));
        $this->assertSame(FiscalYearRefusal::HasPendings, app(FiscalYearServiceInterface::class)->deletionRefusal($next->id));
    }

    protected function anArchivedActivity(): string
    {
        $id = $this->anActivity()->id;
        app(ActivityServiceInterface::class)->archive($id, null);

        return $id;
    }

    /**
     * 2025 and 2026, both open
     *
     * @return array{FiscalYear, FiscalYear}
     */
    private function twoYears(): array
    {
        return [$this->firstYear('2025-01-01'), app(FiscalYearServiceInterface::class)->openNext(null)];
    }

    private function service(): PendingServiceInterface
    {
        return app(PendingServiceInterface::class);
    }

    private function read(string $id): string
    {
        $pending = app(PendingRepositoryInterface::class)->find($id);

        return $pending instanceof PendingItem ? $pending->fingerprint() : '';
    }

    private function assertRefused(PendingRefusal $reason, Closure $change): void
    {
        $this->assertThrows($change, static fn (Throwable $e): bool => $e instanceof PendingRefusedException && $e->reason === $reason);
    }
}
