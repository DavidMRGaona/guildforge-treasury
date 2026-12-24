<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Notifications\GrantDeadlineNotification;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * One person shares an entry to a grant while another changes the grant, or shares the same entry, on
 * two connections of PostgreSQL
 */
final class SimultaneousGrantsTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_a_grant_is_not_refused_while_money_is_shared_to_it(): void
    {
        $this->onTwoConnections(function (string $other): void {
            [$grant, $entry] = $this->aGrantAndAnExpense();
            $refuse = fn (): Grant => $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Rejected));

            $this->whileSharing($grant, $entry, $other, $refuse, 'treasury_locks');

            $this->assertThrows($refuse(...), static fn (Throwable $e): bool => $e instanceof GrantRefusedException && $e->reason === GrantRefusal::HasShares);
        });
    }

    public function test_the_same_expense_is_not_shared_twice(): void
    {
        $this->onTwoConnections(function (string $other): void {
            [$grant, $entry] = $this->aGrantAndAnExpense();
            $share = fn () => $this->spend($grant, $entry);

            $this->whileSharing($grant, $entry, $other, $share, 'treasury_entries');

            $this->assertThrows($share, static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::ChangedMeanwhile);
            $this->assertDatabaseCount('treasury_grant_shares', 1);
        });
    }

    public function test_a_deadline_is_told_once_though_the_task_runs_twice_at_once(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            Notification::fake();
            $manager = $this->userWith(TreasuryPermissions::MANAGE);
            $activity = $this->anActivity();
            app(GrantServiceInterface::class)->create($this->grantData($activity->id, data: ['justifyBy' => new DateTimeImmutable('2026-06-20')]), null);
            $reminders = app(GrantRemindersInterface::class);

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $this->assertSame(0, $reminders->send());
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            // It waits for the other to know whether it was told, and tells nothing meanwhile
            $this->assertSame(1, $reminders->send());
            DB::connection($first)->commit();
            $this->assertSame(0, $reminders->send());

            $this->assertDatabaseCount('treasury_grant_reminders', 1);
            Notification::assertSentToTimes($manager, GrantDeadlineNotification::class, 1);
        });
    }

    /**
     * What the other person does waits for the first one, and is left on the other connection
     *
     * @param  callable(): mixed  $write
     */
    private function whileSharing(Grant $grant, Entry $entry, string $other, callable $write, string $waitsFor): void
    {
        $first = DB::getDefaultConnection();
        DB::beginTransaction();
        $this->spend($grant, $entry);

        DB::setDefaultConnection($other);
        DB::statement("SET lock_timeout = '200ms'");
        $this->assertThrows($write(...), static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), $waitsFor));

        DB::connection($first)->commit();
    }

    /**
     * @return array{Grant, Entry}
     */
    private function aGrantAndAnExpense(): array
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->firstYear();

        return [$this->aGrant(), $this->anEntry(categoryId: $this->aCategory()->id)];
    }

    private function spend(Grant $grant, Entry $entry): void
    {
        app(EntryServiceInterface::class)->spendOnGrant($grant->id, [$entry->id => Money::fromCents(1_000)], null);
    }
}
