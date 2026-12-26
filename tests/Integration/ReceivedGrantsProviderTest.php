<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use App\Application\Association\Grants\Services\ReceivedGrantsInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Services\TreasuryReceivedGrants;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Association\Grants\ReceivedGrantsProviderTestCase;

final class ReceivedGrantsProviderTest extends ReceivedGrantsProviderTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected function receivedGrantsProvider(): ReceivedGrantsProviderInterface
    {
        return app(TreasuryReceivedGrants::class);
    }

    protected function createAwardedGrants(): array
    {
        $statuses = array_values(array_filter(GrantStatus::cases(), static fn (GrantStatus $status): bool => $status->wasGranted()));
        $this->assertContains(GrantStatus::Justified, $statuses);
        $this->assertContains(GrantStatus::Closed, $statuses);

        return array_map(fn (GrantStatus $status): string => $this->aGrant(status: $status)->id, $statuses);
    }

    protected function createGrantsNotAwarded(): void
    {
        $this->aGrant(status: GrantStatus::Requested);
        $this->aGrant(status: GrantStatus::Rejected);
    }

    public function test_it_tells_the_grant_and_what_the_ledger_says_of_it(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->firstYear();
        $grant = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, data: [
            'purpose' => "Premios del torneo\ny carteles", 'notes' => 'Llamar a Ana', 'report' => 'Lo que se hizo', 'grantedOn' => new DateTimeImmutable('2025-12-20'),
        ]), null);
        $category = $this->usual('Subvenciones de la actividad');
        $this->anEntry(EntryKind::Income, 60_000, '2026-02-01', categoryId: $category, grants: [$this->share($grant, GrantShareKind::Received, 60_000)]);
        $this->anEntry(EntryKind::Income, 40_000, '2026-04-01', categoryId: $category, grants: [$this->share($grant, GrantShareKind::Received, 30_000)]);
        $this->anEntry(cents: 70_000, grants: [$this->share($grant, GrantShareKind::Spent, 70_000)]);
        $this->anEntry(cents: 5_000, grants: [$this->share($grant, GrantShareKind::Repaid, 5_000)]);

        $this->assertEquals(
            [new ReceivedGrantDTO($grant->id, 'Ayuntamiento', '2026/14', 'Premios del torneo y carteles', '2025-12-20', 100_000, 90_000, 5_000)],
            $this->receivedGrantsProvider()->receivedGrants(),
        );
    }

    public function test_what_was_undone_does_not_count_as_received(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $grant = $this->aGrant();
        $entry = $this->anEntry(EntryKind::Income, 60_000, '2025-02-01', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 60_000)]);
        $this->approved($year);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-03-01'), Money::fromCents(60_000), 'Contraasiento', 'No era de esta'));

        $this->assertSame(0, $this->receivedGrantsProvider()->receivedGrants()[0]->receivedCents);
    }

    public function test_what_was_given_back_and_undone_does_not_count_as_returned(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $grant = $this->aGrant();
        $this->anEntry(EntryKind::Income, 60_000, '2025-02-01', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 60_000)]);
        $repaid = $this->anEntry(cents: 10_000, on: '2025-03-01', grants: [$this->share($grant, GrantShareKind::Repaid, 10_000)]);
        $this->assertSame(10_000, $this->receivedGrantsProvider()->receivedGrants()[0]->returnedCents);
        $this->approved($year);
        $this->reverse($repaid->id, new ReversalDataDTO(new DateTimeImmutable('2026-03-01'), Money::fromCents(10_000), 'Contraasiento', 'No había que devolverlo'));

        $told = $this->receivedGrantsProvider()->receivedGrants()[0];
        $this->assertSame([60_000, 0], [$told->receivedCents, $told->returnedCents]);
    }

    /** Only rows changed by hand say so, and one must not leave every grant unread */
    public function test_less_than_nothing_is_told_as_nothing_and_left_in_the_log(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->firstYear();
        $grant = $this->aGrant();
        $this->anEntry(EntryKind::Income, 60_000, '2026-02-01', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 60_000)]);
        DB::table('treasury_grant_shares')->update(['counted_cents' => -60_000]);
        $log = Log::spy();

        $this->assertSame(0, $this->receivedGrantsProvider()->receivedGrants()[0]->receivedCents);

        $log->shouldHaveReceived('warning')->once()->with('The ledger says less than nothing of a grant', ['grant_id' => $grant->id]);
    }

    /**
     * The form takes a text that looks blank and is not. The core refuses it, and would leave every
     * grant unread for one.
     */
    #[DataProvider('invisibleTexts')]
    public function test_a_name_that_only_looks_blank_does_not_leave_the_rest_unread(string $invisible): void
    {
        $blank = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, data: ['granter' => $invisible, 'reference' => $invisible]), null);
        $other = $this->aGrant();

        $result = app(ReceivedGrantsInterface::class)->current();

        $this->assertTrue($result->isRead());
        $this->assertSame(['Sin indicar', 'Sin indicar'], [$result->find($blank->id)?->grantor, $result->find($blank->id)?->reference]);
        $this->assertSame('Ayuntamiento', $result->find($other->id)?->grantor);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invisibleTexts(): iterable
    {
        yield 'zero-width space' => ["\u{200B}"];
        yield 'soft hyphen' => ["\u{00AD}"];
        yield 'word joiner' => ["\u{2060}"];
        yield 'byte order mark' => ["\u{FEFF}"];
        yield 'several, with a space between' => ["\u{200B} \u{2060}"];
    }

    public function test_more_grants_take_no_more_queries(): void
    {
        $this->aGrant();
        $queries = $this->queries();
        $this->aGrant(status: GrantStatus::Closed);
        $this->aGrant(status: GrantStatus::Justified);

        $this->assertSame($queries, $this->queries());
    }

    private function queries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->receivedGrantsProvider()->receivedGrants();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
