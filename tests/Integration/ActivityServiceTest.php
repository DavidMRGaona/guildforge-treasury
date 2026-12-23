<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

final class ActivityServiceTest extends ModuleTestCase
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
        $activity = $this->service()->create(new ActivityDataDTO(' Jornadas 2026 ', 'En mayo', new DateTimeImmutable('2026-05-02'), new DateTimeImmutable('2026-05-03')), $actor);
        $stored = TreasuryActivityModel::query()->findOrFail($activity->id);
        $this->assertSame(
            ['Jornadas 2026', 'En mayo', '2026-05-02', '2026-05-03', null, null, false],
            [$stored->name, $stored->description, $stored->starts_on?->format('Y-m-d'), $stored->ends_on?->format('Y-m-d'), $stored->link_type, $stored->link_id, $stored->isArchived()],
        );

        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas de mayo'), $actor);
        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas de mayo'), $actor);
        $this->service()->delete($activity->id, $actor);

        $this->assertDatabaseCount('treasury_activities', 0);
        $this->assertSame([
            ['created', $actor, []],
            ['updated', $actor, ['activity_name: Jornadas 2026 → Jornadas de mayo', 'description: En mayo → -', 'starts_on: 2026-05-02 → -', 'ends_on: 2026-05-03 → -']],
            ['deleted', $actor, ['activity_name: Jornadas de mayo → -']],
        ], $this->history(ChangeSubject::Activity, $activity->id));
    }

    public function test_names_are_never_repeated(): void
    {
        $activity = $this->anActivity('Jornadas Ñ');
        $other = $this->anActivity('Torneo');

        $this->assertRefused(ActivityRefusal::NameTaken, fn () => $this->anActivity('jornadas ñ'));
        $this->assertRefused(ActivityRefusal::NameTaken, fn () => $this->editActivity($other->id, new ActivityDataDTO('JORNADAS Ñ')));
        $this->assertSame('JORNADAS ñ', $this->editActivity($activity->id, new ActivityDataDTO('JORNADAS ñ'))->name->value);
    }

    public function test_a_change_made_on_an_older_reading_undoes_nothing(): void
    {
        $activity = $this->anActivity();
        $this->editActivity($activity->id, new ActivityDataDTO('De otra persona'));

        $this->assertRefused(ActivityRefusal::ChangedMeanwhile, fn () => $this->service()->update($activity->id, new ActivityDataDTO('Mía'), $activity->fingerprint(), null));
        $this->assertDatabaseHas('treasury_activities', ['name' => 'De otra persona']);
    }

    public function test_an_archived_one_only_changes_once_it_is_recovered(): void
    {
        $actor = UserModel::factory()->create()->id;
        $activity = $this->anActivity();
        $this->service()->archive($activity->id, $actor);
        // Asked for twice: it is done already, and told once
        $this->service()->archive($activity->id, $actor);

        $this->assertRefused(ActivityRefusal::Archived, fn () => $this->editActivity($activity->id, new ActivityDataDTO('Otra')));
        $this->service()->recover($activity->id, $actor);
        $this->service()->recover($activity->id, $actor);
        $this->editActivity($activity->id, new ActivityDataDTO('Otra'));

        $this->assertSame(['created', 'archived', 'recovered', 'updated'], array_column($this->history(ChangeSubject::Activity, $activity->id), 0));
    }

    public function test_one_with_entries_is_not_deleted(): void
    {
        $this->firstYear();
        $activity = $this->anActivity();
        $entry = $this->anEntry(activityId: $activity->id);

        $this->assertSame(ActivityRefusal::HasEntries, $this->service()->deletionRefusal($activity->id));
        $this->assertRefused(ActivityRefusal::HasEntries, fn () => $this->service()->delete($activity->id, null));

        $this->editEntry($entry->id, $this->entryData());
        $this->service()->delete($activity->id, null);
        $this->assertThrows(fn () => $this->service()->deletionRefusal($activity->id), ActivityNotFoundException::class);
    }

    public function test_it_links_only_to_what_whoever_links_it_may_see(): void
    {
        $viewer = UserModel::factory()->create()->id;
        $event = EventModel::factory()->published()->create();
        $draft = EventModel::factory()->draft()->create();
        $link = new RecordLink('event', $event->id);
        $activity = $this->service()->create(new ActivityDataDTO('Jornadas', link: $link), $viewer);

        $this->assertDatabaseHas('treasury_activities', ['link_type' => 'event', 'link_id' => $event->id]);
        $this->assertRefused(ActivityRefusal::LinkUnavailable, fn () => $this->service()->create(new ActivityDataDTO('Otra', link: new RecordLink('event', $draft->id)), $viewer));
        $this->assertRefused(ActivityRefusal::LinkUnavailable, fn () => $this->service()->create(new ActivityDataDTO('Otra', link: new RecordLink('nothing', '1')), $viewer));

        // Not there any more: it is kept while nobody chooses another, and not chosen again
        $event->delete();
        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas de mayo', link: $link), $viewer);
        $this->assertDatabaseHas('treasury_activities', ['name' => 'Jornadas de mayo', 'link_id' => $event->id]);
        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas de mayo'), $viewer);
        $this->assertRefused(ActivityRefusal::LinkUnavailable, fn () => $this->editActivity($activity->id, new ActivityDataDTO('Jornadas de mayo', link: $link), $viewer));
    }

    public function test_a_change_or_an_archive_meanwhile_is_told_before_what_became_of_the_link(): void
    {
        $viewer = UserModel::factory()->create()->id;
        $event = EventModel::factory()->published()->create();
        $link = new RecordLink('event', $event->id);
        $activity = $this->service()->create(new ActivityDataDTO('Jornadas', link: $link), $viewer);
        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas'), $viewer);
        $event->delete();
        $save = fn () => $this->service()->update($activity->id, new ActivityDataDTO('Jornadas', 'En mayo', link: $link), $activity->fingerprint(), $viewer);

        $this->assertRefused(ActivityRefusal::ChangedMeanwhile, $save);
        $this->service()->archive($activity->id, null);
        $this->assertRefused(ActivityRefusal::Archived, $save);
    }

    public function test_income_and_expenses_say_which_activity_they_are_of(): void
    {
        $this->firstYear();
        $activity = $this->anActivity('Jornadas');
        $entry = $this->anEntry(activityId: $activity->id);
        $this->assertSame($activity->id, $entry->activityId);

        $other = $this->anActivity('Torneo');
        $this->editEntry($entry->id, $this->entryData(activityId: $other->id));
        $this->editEntry($entry->id, $this->entryData());
        $this->assertSame([
            ['created', null, []],
            ['updated', null, ['activity: Jornadas → Torneo']],
            ['updated', null, ['activity: Torneo → -']],
        ], $this->history(ChangeSubject::Entry, $entry->id));

        // What only moves money is of none
        $transfer = $this->anEntry(EntryKind::Transfer, toAccountId: $this->anAccount('Caja')->id, activityId: $activity->id);
        $this->assertNull($transfer->activityId);
    }

    public function test_an_archived_activity_is_kept_and_not_chosen(): void
    {
        $this->firstYear();
        $activity = $this->anActivity('Jornadas');
        $entry = $this->anEntry(activityId: $activity->id);
        $this->service()->archive($activity->id, null);

        $this->assertSame(2_000, $this->editEntry($entry->id, $this->entryData(cents: 2_000, activityId: $activity->id))->amount->cents);
        $this->assertEntryRefused(fn () => $this->anEntry(activityId: $activity->id));
        $this->assertEntryRefused(fn () => $this->anEntry(activityId: '0190a000-0000-7000-8000-000000000000'));

        $this->editEntry($entry->id, $this->entryData());
        $this->assertEntryRefused(fn () => $this->editEntry($entry->id, $this->entryData(activityId: $activity->id)));
    }

    public function test_a_reversal_is_of_the_activity_of_what_it_undoes(): void
    {
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $activity = $this->anActivity();
        $entry = $this->anEntry(cents: 5_000, on: '2025-02-01', activityId: $activity->id);
        $this->approved($year);
        $this->service()->archive($activity->id, null);

        $reversal = $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-02-01'), Money::fromCents(1_000), 'Contraasiento', 'De más'));
        $this->assertSame($activity->id, $reversal->activityId);

        // Whatever is asked for
        $changed = $this->editEntry($reversal->id, $this->entryData(cents: 500, on: '2026-02-01', notes: 'De más'));
        $this->assertSame($activity->id, $changed->activityId);
        $this->assertSame(-4_500, (int) TreasuryEntryModel::query()->where('activity_id', $activity->id)->sum('effect_cents'));
    }

    public function test_the_activity_of_an_entry_does_not_change_once_its_year_is_closed(): void
    {
        $year = $this->firstYear('2025-01-01');
        $activity = $this->anActivity();
        $entry = $this->anEntry(on: '2025-02-01');
        $this->closed($year);

        $this->assertThrows(
            fn () => $this->editEntry($entry->id, $this->entryData(on: '2025-02-01', activityId: $activity->id)),
            static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::YearClosed,
        );
    }

    /**
     * @param  callable(): mixed  $write
     */
    private function assertRefused(ActivityRefusal $reason, callable $write): void
    {
        $this->assertThrows($write(...), static fn (Throwable $e): bool => $e instanceof ActivityRefusedException && $e->reason === $reason);
    }

    /**
     * @param  callable(): mixed  $write
     */
    private function assertEntryRefused(callable $write): void
    {
        $this->assertThrows($write(...), static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::ActivityUnavailable);
    }

    private function service(): ActivityServiceInterface
    {
        return app(ActivityServiceInterface::class);
    }
}
