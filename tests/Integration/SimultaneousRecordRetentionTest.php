<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\RecordRetentionInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Services\UsualCategories;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Throwable;

/**
 * Somebody writes in the treasury while the old suppliers and vouchers go, on two connections of PostgreSQL
 */
final class SimultaneousRecordRetentionTest extends ModuleTestCase
{
    use CreatesTreasury;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
    }

    public function test_the_vouchers_somebody_is_writing_are_waited_for_and_go_too(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $entry = $this->anOldEntry();
            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $this->addVoucher($entry);
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($this->forget(...), $this->waitsFor('treasury_entries'));
            DB::connection($first)->commit();

            $this->forget();
            $this->assertDatabaseCount('treasury_vouchers', 0, $other);
        });
    }

    public function test_whoever_adds_one_meanwhile_waits_and_is_refused(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $entry = $this->anOldEntry();
            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $this->forget();
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows(fn () => $this->addVoucher($entry), $this->waitsFor('treasury_entries'));
            DB::connection($first)->commit();

            $this->assertThrows(fn () => $this->addVoucher($entry), static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::Forgotten);
        });
    }

    public function test_a_grant_that_is_being_opened_again_is_waited_for_and_keeps_its_own(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $entry = $this->anOldEntry(isOfGrant: true);
            $grant = app(GrantRepositoryInterface::class)->find((string) DB::table('treasury_grants')->value('id'));
            $this->assertInstanceOf(Grant::class, $grant);
            $this->closeGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));
            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified));
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($this->forget(...), $this->waitsFor('treasury_locks'));
            DB::connection($first)->commit();

            $this->forget();
            $this->assertNull(DB::table('treasury_entries')->where('id', $entry)->value('forgotten_at'));
        });
    }

    /** Or the whole list it read would be written back, with the name in it */
    public function test_the_history_of_what_was_deleted_waits_for_a_name_that_is_being_taken_out(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            app(UsualCategories::class)->create();
            $year = $this->firstYear();
            $entry = app(EntryServiceInterface::class)->create($this->entryData(counterparty: 'Ana García'), new VoucherList, null);
            $this->deleteEntry($entry->id);
            // Not so long ago: nothing else is to go, which would wait on its own
            $this->travelTo('2037-01-10 10:00:00');
            $this->approved($year);
            $this->travelTo('2037-03-01 10:00:00');
            $name = SearchedName::fromString('Ana García');
            $removal = app(NameRemovalInterface::class);
            $keys = array_map(static fn (NameMatchDTO $match): string => $match->key(), app(NameSearchInterface::class)->find([$name]));
            $this->assertNotSame([], $keys);
            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $removal->remove($name, $keys, null);
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($this->forget(...), $this->waitsFor('treasury_locks'));
            DB::connection($first)->commit();

            $this->forget();
            $this->assertStringNotContainsString('Ana Garc', (string) DB::table('treasury_changes')->pluck('changes')->implode(' '));
        });
    }

    /**
     * One of a year approved longer ago than the period
     */
    private function anOldEntry(bool $isOfGrant = false): string
    {
        $this->travelTo('2026-06-15 10:00:00');
        // Another of these tests may have deleted them
        app(UsualCategories::class)->create();
        $year = $this->firstYear();
        $entry = $isOfGrant ? $this->anEntryOfAGrant() : $this->anEntry()->id;
        $this->travelTo('2027-03-01 10:00:00');
        $this->approved($year);
        $this->travelTo('2040-01-01 10:00:00');

        return $entry;
    }

    private function anEntryOfAGrant(): string
    {
        $grant = $this->aGrant();

        return $this->anEntry(activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 1_000)])->id;
    }

    private function forget(): int
    {
        return app(RecordRetentionInterface::class)->forgetOld();
    }

    private function addVoucher(string $entry): void
    {
        $vouchers = app(VoucherServiceInterface::class);
        $vouchers->save($entry, new VoucherList([new Voucher(null, 'https://example.org/1')]), $vouchers->of($entry)->fingerprint(), null);
    }

    /**
     * @return Closure(Throwable): bool
     */
    private function waitsFor(string $table): Closure
    {
        return static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), $table);
    }
}
