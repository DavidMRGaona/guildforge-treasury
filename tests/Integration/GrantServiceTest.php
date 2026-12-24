<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

final class GrantServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_one_is_added_changed_and_deleted_leaving_its_trace(): void
    {
        $actor = UserModel::factory()->create()->id;
        $activity = $this->anActivity();
        $grant = $this->service()->create($this->grantData($activity->id, GrantStatus::Requested, [
            'purpose' => 'Premios', 'requested' => Money::fromCents(200_000), 'granted' => null, 'grantedOn' => null,
        ]), $actor);

        $granted = $this->grantData($activity->id, GrantStatus::Granted, [
            'purpose' => 'Premios', 'requested' => Money::fromCents(200_000), 'runsFrom' => new DateTimeImmutable('2026-01-01'),
            'runsUntil' => new DateTimeImmutable('2026-12-31'), 'justifyBy' => new DateTimeImmutable('2027-01-31'), 'report' => 'Se hizo', 'notes' => 'Nota',
        ]);
        $this->editGrant($grant->id, $granted, $actor);
        // Saved as it was: nothing to tell
        $this->editGrant($grant->id, $granted, $actor);

        $stored = TreasuryGrantModel::query()->findOrFail($grant->id);
        $this->assertSame(
            ['Ayuntamiento', '2026/14', 'Premios', $activity->id, 'granted', 200_000, 100_000, '2026-02-01', '2026-01-01', '2026-12-31', '2027-01-31', 'Se hizo', 'Nota'],
            [
                $stored->granter, $stored->reference, $stored->purpose, $stored->activity_id, $stored->status, $stored->requested_cents, $stored->granted_cents,
                $stored->granted_on?->format('Y-m-d'), $stored->runs_from?->format('Y-m-d'), $stored->runs_until?->format('Y-m-d'), $stored->justify_by?->format('Y-m-d'), $stored->report, $stored->notes,
            ],
        );

        $this->service()->delete($grant->id, $actor);

        $this->assertDatabaseCount('treasury_grants', 0);
        $history = $this->history(ChangeSubject::Grant, $grant->id);
        $this->assertSame(['created', 'updated', 'deleted'], array_column($history, 0));
        $this->assertSame([
            'grant_status: requested → granted', 'granted_amount: - → 100000', 'granted_on: - → 2026-02-01', 'runs_from: - → 2026-01-01',
            'runs_until: - → 2026-12-31', 'justify_by: - → 2027-01-31', 'report: - → Se hizo', 'notes: - → Nota',
        ], $history[1][2]);
        $this->assertContains('activity: Jornadas 2026 → -', $history[2][2]);
        $this->assertThrows(fn () => $this->service()->delete($grant->id, $actor), GrantNotFoundException::class);
    }

    public function test_a_change_made_on_an_older_reading_undoes_nothing(): void
    {
        $grant = $this->aGrant();
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['notes' => 'De otra persona']));

        $this->assertRefused(GrantRefusal::ChangedMeanwhile, fn () => $this->service()->update($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted), $grant->fingerprint(), null));
        $this->assertDatabaseHas('treasury_grants', ['notes' => 'De otra persona']);
    }

    public function test_it_is_of_an_activity_that_takes_new_things(): void
    {
        $archived = $this->anActivity('Archivada');
        app(ActivityServiceInterface::class)->archive($archived->id, null);
        $grant = $this->aGrant();

        foreach ([$archived->id, '0190a000-0000-7000-8000-000000000000'] as $activityId) {
            $this->assertRefused(GrantRefusal::ActivityUnavailable, fn () => $this->service()->create($this->grantData($activityId, GrantStatus::Granted), null));
            $this->assertRefused(GrantRefusal::ActivityUnavailable, fn () => $this->editGrant($grant->id, $this->grantData($activityId, GrantStatus::Granted)));
        }
        $this->assertThrows(fn () => $this->service()->create($this->grantData($grant->activityId, GrantStatus::Granted, ['granted' => null]), null), InvalidArgumentException::class);
    }

    public function test_its_activity_waits_for_it_to_be_over(): void
    {
        $activities = app(ActivityServiceInterface::class);
        $activity = $this->anActivity();
        $grant = $this->aGrant($activity->id, GrantStatus::Requested);

        foreach ([GrantStatus::Requested, GrantStatus::Granted, GrantStatus::Justified] as $status) {
            $this->editGrant($grant->id, $this->grantData($activity->id, $status));
            $this->assertActivityRefused(ActivityRefusal::HasOpenGrants, fn () => $activities->archive($activity->id, null));
        }

        $this->editGrant($grant->id, $this->grantData($activity->id, GrantStatus::Closed));
        $activities->archive($activity->id, null);
        $this->assertTrue(TreasuryActivityModel::query()->findOrFail($activity->id)->isArchived());

        // It still changes, as long as nothing more is expected of it
        $this->editGrant($grant->id, $this->grantData($activity->id, GrantStatus::Closed, ['notes' => 'Archivada en papel']));
        $this->assertRefused(GrantRefusal::ActivityArchived, fn () => $this->editGrant($grant->id, $this->grantData($activity->id, GrantStatus::Granted)));
    }

    public function test_an_activity_with_a_grant_is_not_deleted(): void
    {
        $activities = app(ActivityServiceInterface::class);
        $activity = $this->anActivity();
        $grant = $this->aGrant($activity->id, GrantStatus::Rejected);

        $this->assertSame(ActivityRefusal::HasGrants, $activities->deletionRefusal($activity->id));
        $this->assertActivityRefused(ActivityRefusal::HasGrants, fn () => $activities->delete($activity->id, null));
        $this->assertFalse(TreasuryActivityModel::query()->findOrFail($activity->id)->mayBeDeleted());
        $this->assertFalse(TreasuryActivityModel::query()->withExists(['entries', 'budgets', 'grants'])->findOrFail($activity->id)->mayBeDeleted());

        $this->service()->delete($grant->id, null);
        $activities->delete($activity->id, null);
        $this->assertDatabaseCount('treasury_activities', 0);
    }

    public function test_with_money_shared_to_it_it_is_neither_deleted_nor_refused(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->anEntry(grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);

        $this->assertSame(GrantRefusal::HasShares, $this->service()->deletionRefusal($grant->id));
        $this->assertRefused(GrantRefusal::HasShares, fn () => $this->service()->delete($grant->id, null));
        foreach ([GrantStatus::Requested, GrantStatus::Rejected] as $status) {
            $this->assertRefused(GrantRefusal::HasShares, fn () => $this->editGrant($grant->id, $this->grantData($grant->activityId, $status)));
        }

        // Until its year is approved, even its activity changes
        $other = $this->anActivity('Torneo');
        $this->editGrant($grant->id, $this->grantData($other->id, GrantStatus::Granted));

        $this->editEntry($entry->id, $this->entryData());
        $this->assertNull($this->service()->deletionRefusal($grant->id));
        $this->editGrant($grant->id, $this->grantData($other->id, GrantStatus::Rejected));
        $this->service()->delete($grant->id, null);
        $this->assertDatabaseCount('treasury_grants', 0);
    }

    public function test_once_an_approved_year_shares_money_to_it_only_its_activity_is_fixed(): void
    {
        $year = $this->firstYear('2025-01-01');
        $grant = $this->aGrant();
        $this->anEntry(on: '2025-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);
        $this->approved($year);

        $this->assertRefused(GrantRefusal::ActivityFixed, fn () => $this->editGrant($grant->id, $this->grantData($this->anActivity('Torneo')->id, GrantStatus::Granted)));

        // An extension or another amount may come after the assembly, and changes no figure of the year
        $changed = $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified, [
            'granted' => Money::fromCents(80_000), 'justifyBy' => new DateTimeImmutable('2026-09-30'), 'report' => 'Se hizo', 'notes' => 'Prórroga',
        ]));
        $this->assertSame([80_000, '2026-09-30', GrantStatus::Justified], [$changed->granted?->cents, $changed->justifyBy?->format('Y-m-d'), $changed->status]);
    }

    public function test_what_it_pays_for_and_is_still_to_be_paid_fixes_its_activity_too(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $year = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 0]));
        $grant = $this->aGrant();
        $this->aPending($year, categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, grantId: $grant->id);
        $other = $this->anActivity('Torneo')->id;
        $this->approved($year);

        $this->assertRefused(GrantRefusal::ActivityFixed, fn () => $this->editGrant($grant->id, $this->grantData($other)));
    }

    /**
     * @param  callable(): mixed  $write
     */
    private function assertRefused(GrantRefusal $reason, callable $write): void
    {
        $this->assertThrows($write(...), static fn (Throwable $e): bool => $e instanceof GrantRefusedException && $e->reason === $reason);
    }

    /**
     * @param  callable(): mixed  $write
     */
    private function assertActivityRefused(ActivityRefusal $reason, callable $write): void
    {
        $this->assertThrows($write(...), static fn (Throwable $e): bool => $e instanceof ActivityRefusedException && $e->reason === $reason);
    }

    private function service(): GrantServiceInterface
    {
        return app(GrantServiceInterface::class);
    }
}
