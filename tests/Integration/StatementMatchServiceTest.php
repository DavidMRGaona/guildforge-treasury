<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\StatementCandidateDTO;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Application\Services\StatementStandingsInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;
use Modules\Treasury\Jobs\LookOverStatementsJob;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Throwable;

final class StatementMatchServiceTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use ImportsStatements;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /** @var array{bank: string, cash: string, unclassified: string} */
    private array $accounts;

    private string $bank;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        InMemoryPaymentSource::install($this->app);
        $this->accounts = $this->accountsForPayments();
        $this->bank = $this->accounts['bank'];
        $this->year = $this->firstYear('2026-01-01', $this->opening([...array_fill_keys($this->accounts, 0), $this->bank => 10_000]));
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    public function test_an_entry_of_the_ledger_is_what_a_line_says(): void
    {
        $entry = $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank);
        [$line] = $this->bankSays(['260306', -1_250, 'LUZ']);

        $this->assertSame([$entry->id], $this->suggestedFor($line));
        $this->matching()->match($line, [$entry->id], null);

        $this->assertSame([], $this->pendingLines());
        $this->assertSame([], $this->suggestedFor($line));
        $this->assertSame(['matched', null, ['statement_on: - → 2026-03-06']], $this->history(ChangeSubject::Entry, $entry->id)[1]);
    }

    public function test_several_entries_add_up_to_a_line_whichever_way_they_go(): void
    {
        $sales = $this->anEntry(EntryKind::Income, 10_000, '2026-03-04', $this->bank);
        $commission = $this->anEntry(EntryKind::Expense, 150, '2026-03-04', $this->bank);
        [$line] = $this->bankSays(['260304', 9_850, 'TPV']);

        $this->assertRefused(StatementRefusal::OtherAmount, fn () => $this->matching()->match($line, [$sales->id], null));
        $this->assertRefused(StatementRefusal::OtherAmount, fn () => $this->matching()->match($line, [], null));
        $this->matching()->match($line, [$sales->id, $commission->id], null);

        $this->assertSame([], $this->pendingLines());
    }

    public function test_an_entry_goes_with_one_line_of_an_account(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        $elsewhere = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->accounts['cash']);
        [$one, $other] = $this->bankSays(['260304', -1_000, 'UNO'], ['260305', -1_000, 'OTRO']);
        $this->matching()->match($one, [$entry->id], null);

        $this->assertRefused(StatementRefusal::EntryUnavailable, fn () => $this->matching()->match($other, [$entry->id], null));
        $this->assertRefused(StatementRefusal::EntryUnavailable, fn () => $this->matching()->match($other, [$elsewhere->id], null));
        $this->assertRefused(StatementRefusal::NotPending, fn () => $this->matching()->match($one, [$entry->id], null));
    }

    public function test_a_transfer_goes_with_a_line_of_each_of_its_accounts(): void
    {
        $savings = $this->anAccount('Ahorro', iban: self::OTHER_IBAN)->id;
        [$out] = $this->bankSays(['260304', -5_000, 'TRASPASO']);
        $entry = $this->matching()->enter($out, new StatementEntryDTO(EntryKind::Transfer, 'A la cuenta de ahorro', otherAccountId: $savings), null);
        [$in] = $this->says($savings, ['260305', 5_000, 'TRASPASO RECIBIDO']);

        $this->assertSame([$this->bank, $savings], [$entry->accountId, $entry->toAccountId]);
        $this->assertSame([$entry->id], $this->suggestedFor($in));
        $this->matching()->match($in, [$entry->id], null);
        $this->assertSame([], $this->pendingLines());

        // Undoing the one it was written from takes it away, so the other waits again
        $this->assertTrue($this->matching()->undoing($out)->isElsewhere);
        $this->undo($out);
        $this->assertSame([$out, $in], $this->pendingLines());
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_money_that_comes_from_another_account_is_entered_the_other_way(): void
    {
        [$line] = $this->bankSays(['260304', 5_000, 'INGRESO EN EFECTIVO']);
        $entry = $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Transfer, null, otherAccountId: $this->accounts['cash']), null);

        $this->assertSame([$this->accounts['cash'], $this->bank, 'INGRESO EN EFECTIVO'], [$entry->accountId, $entry->toAccountId, $entry->concept]);
    }

    public function test_a_line_is_written_in_the_ledger_as_the_bank_says_it(): void
    {
        [$line, $loan] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ'], ['260305', 20_000, 'PRESTAMO']);
        $entry = $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Expense, 'Luz de marzo', $this->usual('Alquiler del local'), counterparty: 'Eléctrica'), null);

        $this->assertSame(['2026-03-04', $this->bank, 1_250, 'Luz de marzo'], [$entry->occurredOn->format('Y-m-d'), $entry->accountId, $entry->amount->cents, $entry->concept]);
        $this->assertTrue(TreasuryStatementMatchModel::query()->sole()->is_entered);

        $this->matching()->enter($loan, new StatementEntryDTO(EntryKind::Equity, null, $this->anEquityCategory()->id, EquityMovement::LoanReceived), null);
        $this->assertSame([], $this->pendingLines());
    }

    /**
     * 120 € were owed, the bank says 90 € and nothing else is due: the other 30 € count, and undoing the
     * line owes them all again
     */
    public function test_a_line_settles_something_pending_and_undoing_it_leaves_it_pending(): void
    {
        $pending = $this->owed(12_000);
        [$line] = $this->bankSays(['260305', -9_000, 'RECIBO LUZ']);

        $entry = $this->matching()->enter($line, $this->settling($pending, isWhole: true), null);

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'effect_cents' => -9_000, 'settles_pending_id' => $pending, 'settled_cents' => -12_000]);
        $this->assertSame([0, []], [$this->leftOf($pending), $this->pendingLines()]);

        $this->undo($line);
        $this->assertSame([12_000, [$line]], [$this->leftOf($pending), $this->pendingLines()]);
        $this->assertDatabaseCount('treasury_entries', 0);

        // Not whole this time: 30 € are still owed. Undoing the statement opens it again too
        $this->matching()->enter($line, $this->settling($pending), null);
        $this->assertSame(3_000, $this->leftOf($pending));
        $this->undoTheImport();
        $this->assertSame(12_000, $this->leftOf($pending));
    }

    public function test_what_a_line_settled_stays_so_while_its_year_is_closed(): void
    {
        $pending = $this->owed(12_000);
        [$line, $other] = $this->bankSays(['260305', -9_000, 'RECIBO LUZ'], ['260306', -500, 'OTRO']);
        $this->matching()->enter($line, $this->settling($pending, isWhole: true), null);
        $this->travelTo('2027-02-01 10:00:00');
        $this->closed($this->year);
        $copy = app(ClosingServiceInterface::class)->show($this->year->id)->accounts->toJson();

        $this->assertRefused(StatementRefusal::YearNotOpen, fn () => $this->undo($line));
        $this->assertRefused(StatementRefusal::YearNotOpen, fn () => $this->matching()->enter($other, $this->settling($pending), null));
        $this->assertRefused(StatementRefusal::SettledInClosedYear, fn () => $this->undoTheImport());
        $this->assertSame([0, $copy], [$this->leftOf($pending), app(ClosingServiceInterface::class)->show($this->year->id)->accounts->toJson()]);

        $this->reopenYear($this->year->id);
        $this->undoTheImport();
        $this->assertSame(12_000, $this->leftOf($pending));
        $this->assertSame(0, app(ClosingServiceInterface::class)->show($this->year->id)->accounts->balance->gap()->cents);
    }

    public function test_what_a_line_cannot_settle_leaves_it_as_it_was(): void
    {
        $pending = $this->owed(12_000);
        [$in, $one, $other] = $this->bankSays(['260304', 9_000, 'ABONO'], ['260305', -12_000, 'RECIBO'], ['260306', -500, 'OTRO']);
        $refused = fn (EntryRefusal $reason, string $line, StatementEntryDTO $data) => $this->assertThrows(
            fn () => $this->matching()->enter($line, $data, null),
            static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === $reason,
        );

        // Money that came in pays nothing that was owed
        $refused(EntryRefusal::PendingUnavailable, $in, new StatementEntryDTO(EntryKind::Income, 'Abono', $this->usual('Donaciones'), settlesPendingId: $pending));
        $this->matching()->enter($one, $this->settling($pending), null);
        $refused(EntryRefusal::PendingSettled, $other, $this->settling($pending));

        $this->assertSame([$in, $other], $this->pendingLines());
        $this->assertDatabaseCount('treasury_entries', 1);
    }

    public function test_several_lines_at_once_settle_nothing(): void
    {
        $pending = $this->owed(12_000);
        $lines = $this->bankSays(['260304', -1_000, 'UNO'], ['260305', -2_000, 'DOS']);

        $this->assertThrows(fn () => $this->matching()->enterMany($lines, $this->settling($pending), null), InvalidArgumentException::class);

        $this->assertSame([12_000, $lines], [$this->leftOf($pending), $this->pendingLines()]);
    }

    public function test_what_was_settled_the_last_time_is_not_proposed_again(): void
    {
        $pending = $this->owed(12_000);
        [$march, $april] = $this->bankSays(['260304', -1_000, 'LUZ'], ['260404', -1_000, 'LUZ']);
        $this->matching()->enter($march, $this->settling($pending), null);

        $this->assertNull($this->matching()->lastTime($april)?->settlesPendingId);
    }

    /**
     * What the first year opened owing
     */
    private function owed(int $cents): string
    {
        $this->correct($this->opening([...array_fill_keys($this->accounts, 0), $this->bank => 10_000], [], [$this->pending(PendingDirection::Payable, 'Luz de diciembre', $cents)]));

        return TreasuryPendingModel::query()->sole()->id;
    }

    private function settling(string $pendingId, bool $isWhole = false): StatementEntryDTO
    {
        return new StatementEntryDTO(EntryKind::Expense, 'Luz de diciembre', $this->usual('Suministros'), settlesPendingId: $pendingId, settlesWhole: $isWhole);
    }

    public function test_what_goes_the_other_way_is_not_written(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ']);

        $this->assertRefused(StatementRefusal::OtherAmount, fn () => $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Income, null, $this->usual('Donaciones')), null));
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_several_are_written_at_once_or_none(): void
    {
        [$one, $other, $in] = $this->bankSays(['260304', -100, 'COMISION'], ['260404', -100, 'COMISION'], ['260405', 100, 'ABONO']);
        $data = new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local'));

        $this->assertRefused(StatementRefusal::BothWays, fn () => $this->matching()->enterMany([$one, $other, $in], $data, null));
        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertSame(2, $this->matching()->enterMany([$one, $other], $data, null));
        $this->assertRefused(StatementRefusal::NotPending, fn () => $this->matching()->enterMany([$one, $in], $data, null));
        $this->assertSame([$in], $this->pendingLines());

        // The first one is written before the second is refused: neither stays
        [$first, $second] = $this->bankSays(['260406', -300, 'TRES'], ['260407', -400, 'CUATRO']);
        $noText = new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local'));
        TreasuryStatementLineModel::query()->whereKey(max($first, $second))->update(['text' => null]);
        $this->assertThrows(fn () => $this->matching()->enterMany([$first, $second], $noText, null), InvalidArgumentException::class);
        $this->assertDatabaseCount('treasury_entries', 2);
        // The same one twice is once
        $this->assertSame(1, $this->matching()->enterMany([min($first, $second), min($first, $second)], $data, null));
        $this->assertRefused(StatementRefusal::TooMany, fn () => $this->matching()->enterMany(array_map(static fn (int $n): string => sprintf('0197b1f0-0000-7000-8000-%012d', $n), range(1, 201)), $data, null));
    }

    public function test_what_was_said_of_the_last_one_like_it_is_proposed(): void
    {
        $activity = $this->anActivity();
        $category = $this->aCategory('Luz');
        [$march, $april, $refund] = $this->bankSays(['260304', -1_250, 'Recibo luz'], ['260404', -1_400, 'RECIBO  LUZ'], ['260405', 1_400, 'RECIBO LUZ']);
        $this->assertNull($this->matching()->lastTime($april));
        $this->matching()->enter($march, new StatementEntryDTO(EntryKind::Expense, 'Luz', $category->id, activityId: $activity->id, counterparty: 'Eléctrica'), null);

        $said = $this->matching()->lastTime($april);
        // Nor who it was: a text any payment may have would name somebody else
        $this->assertSame(['Luz', $category->id, $activity->id, null], [$said?->concept, $said?->categoryId, $said?->activityId, $said?->counterparty]);
        $this->assertNull($this->matching()->lastTime($refund), 'Money the other way is something else');

        $this->editCategory($category->id, new CategoryDataDTO('Luz', CategoryType::Expense, ModelLine::OtherCosts, isActive: false));
        app(ActivityServiceInterface::class)->archive($activity->id, null);
        $said = $this->matching()->lastTime($april);
        $this->assertSame(['Luz', null, null], [$said?->concept, $said?->categoryId, $said?->activityId]);
    }

    public function test_a_line_whose_text_is_gone_proposes_nothing_to_another(): void
    {
        [$march, $april] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ'], ['260404', -1_400, 'RECIBO LUZ']);
        $this->matching()->enter($march, new StatementEntryDTO(EntryKind::Expense, 'Luz', $this->usual('Suministros')), null);
        $this->assertSame('Luz', $this->matching()->lastTime($april)?->concept);

        // What is left of it only keeps the same line from being imported twice
        TreasuryStatementLineModel::query()->whereKey($march)->update(['text' => null]);

        $this->assertNull($this->matching()->lastTime($april));
    }

    public function test_only_lines_of_an_open_year_are_dealt_with(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        [$matched, $line] = $this->bankSays(['260304', -1_000, 'UNO'], ['260305', -1_000, 'OTRO']);
        $this->matching()->match($matched, [$entry->id], null);
        $this->travelTo('2027-02-01 10:00:00');
        $this->closed($this->year);
        $data = new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local'));

        $this->assertRefused(StatementRefusal::YearNotOpen, fn () => $this->matching()->enter($line, $data, null));
        $free = $this->anEntryBefore(1_000);
        $this->assertRefused(StatementRefusal::YearNotOpen, fn () => $this->matching()->match($line, [$free], null));
        $this->assertSame(0, $this->matching()->matchSuggested([$line], null));
        $this->assertRefused(StatementRefusal::YearNotOpen, fn () => $this->undo($matched));
        $this->reopenYear($this->year->id);
        $this->matching()->enter($line, $data, null);
        $this->assertSame([], $this->pendingLines());
    }

    public function test_one_that_goes_with_the_bank_keeps_its_amount_and_its_account(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        [$line] = $this->bankSays(['260304', -1_000, 'UNO']);
        $this->matching()->match($line, [$entry->id], null);

        foreach ([['cents' => 1_100], ['accountId' => $this->accounts['cash']], ['kind' => EntryKind::Income]] as $change) {
            $data = $this->entryData(...[...['cents' => 1_000, 'on' => '2026-03-04', 'accountId' => $this->bank], ...$change]);
            $this->assertThrows(fn () => $this->editEntry($entry->id, $data), static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::Matched);
        }

        $this->editEntry($entry->id, $this->entryData(cents: 1_000, on: '2026-03-05', accountId: $this->bank, concept: 'Otro concepto'));
        $this->undo($line);
        $this->editEntry($entry->id, $this->entryData(cents: 1_100, on: '2026-03-05', accountId: $this->bank));
        $this->assertSame([$line], $this->pendingLines());
    }

    public function test_an_entry_deleted_puts_its_line_back(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        [$line] = $this->bankSays(['260304', -1_000, 'UNO']);
        $this->matching()->match($line, [$entry->id], null);
        $this->deleteEntry($entry->id);

        $this->assertSame([$line], $this->pendingLines());
    }

    public function test_undoing_a_line_leaves_the_entry_that_was_there_already(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        [$line] = $this->bankSays(['260304', -1_000, 'UNO']);
        $this->matching()->match($line, [$entry->id], null);
        $undoing = $this->matching()->undoing($line);

        $this->assertSame([null, 1], [$undoing->entered, $undoing->matched]);
        $this->matching()->undo($line, $undoing->fingerprint, null);
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id]);
        $this->assertSame('unmatched', $this->history(ChangeSubject::Entry, $entry->id)[2][0]);
        $this->assertRefused(StatementRefusal::LineChanged, fn () => $this->matching()->undo($line, $undoing->fingerprint, null));
    }

    public function test_undoing_one_whose_entry_changed_since_is_refused(): void
    {
        [$line] = $this->bankSays(['260304', -1_000, 'UNO']);
        $entry = $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local')), null);
        $read = $this->matching()->undoing($line)->fingerprint;
        $this->editEntry($entry->id, $this->entryData(cents: 1_000, on: '2026-03-04', accountId: $this->bank, concept: 'Otro'));

        $this->assertRefused(StatementRefusal::LineChanged, fn () => $this->matching()->undo($line, $read, null));
        $this->undo($line);
        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertSame([$line], $this->pendingLines());
    }

    public function test_what_is_offered_starts_with_what_is_suggested(): void
    {
        $near = $this->anEntry(cents: 700, on: '2026-03-04', accountId: $this->bank);
        $same = $this->anEntry(cents: 1_000, on: '2026-03-10', accountId: $this->bank);
        $far = $this->anEntry(cents: 1_000, on: '2026-05-10', accountId: $this->bank);
        $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->accounts['cash']);
        [$line] = $this->bankSays(['260304', -1_000, 'UNO']);

        $this->assertSame([$same->id], $this->suggestedFor($line));
        $this->assertSame([$same->id, $near->id, $far->id], array_map(static fn (StatementCandidateDTO $offered): string => $offered->entryId, $this->matching()->offered($line)));
        $this->assertSame([$line], $this->matching()->suggested());
    }

    public function test_only_what_can_be_nothing_else_is_accepted_at_once(): void
    {
        $alone = $this->anEntry(cents: 700, on: '2026-03-04', accountId: $this->bank);
        $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        $lines = $this->bankSays(['260304', -700, 'UNA'], ['260304', -1_000, 'DOS'], ['260305', -1_000, 'TRES']);

        $this->assertSame(1, $this->matching()->matchSuggested($lines, null));
        $this->assertSame([$lines[1], $lines[2]], $this->pendingLines());
        $this->assertSame($alone->id, TreasuryStatementMatchModel::query()->sole()->entry_id);
        $this->assertSame(0, $this->matching()->matchSuggested([$lines[1]], null), 'The other line may be it too, though nobody asks about it');
    }

    public function test_a_fee_goes_with_its_line_by_itself(): void
    {
        $this->aFee('2026-03-10');
        $done = $this->importFile($this->bank, $this->norma43($this->norma43Account([['260312', 3_000, 'TRANSFERENCIA DE ANA']])), fileAccount: 0);

        $this->assertSame(1, $done->matched);
        $this->assertSame([], $this->pendingLines());
        $this->assertContains(['matched_alone', null, ['statement_on: - → 2026-03-12']], $this->history(ChangeSubject::Entry, $this->theEntry()->id));
    }

    public function test_a_fee_that_comes_later_goes_with_its_line_that_night(): void
    {
        [$line] = $this->bankSays(['260312', 3_000, 'TRANSFERENCIA DE ANA']);
        $this->aFee('2026-03-10');
        $this->assertSame([$line], $this->pendingLines());

        LookOverStatementsJob::dispatchSync();
        $this->assertSame([], $this->pendingLines());
    }

    public function test_no_fee_goes_by_itself_when_it_may_be_something_else(): void
    {
        $this->aFee('2026-03-10');
        // Another entry it may be, though farther
        $this->anEntry(EntryKind::Income, 3_000, '2026-03-20', $this->bank);
        [$line] = $this->bankSays(['260312', 3_000, 'TRANSFERENCIA']);

        $this->assertSame([$line], $this->pendingLines());
        $this->assertCount(2, $this->suggestedFor($line));
    }

    public function test_no_fee_goes_by_itself_when_two_lines_may_be_it(): void
    {
        $this->aFee('2026-03-10');

        $this->assertSame($this->bankSays(['260312', 3_000, 'DE ANA'], ['260322', 3_000, 'DE LUIS']), $this->pendingLines());
    }

    public function test_neither_one_paid_long_before_nor_in_cash_nor_one_written_by_hand_goes_by_itself(): void
    {
        $this->aFee('2026-03-01');
        $this->anEntry(EntryKind::Income, 700, '2026-03-12', $this->bank);

        $this->assertSame($this->bankSays(['260312', 3_000, 'DE ANA'], ['260312', 700, 'DONATIVO']), $this->pendingLines());
    }

    public function test_a_fee_somebody_took_from_its_line_never_goes_back_by_itself(): void
    {
        $this->aFee('2026-03-10');
        [$line] = $this->bankSays(['260312', 3_000, 'DE ANA']);
        $this->undo($line);

        $this->assertSame(0, $this->matching()->matchFees());
        $this->assertSame([$line], $this->pendingLines());
    }

    public function test_a_fee_that_changes_or_goes_puts_its_line_back(): void
    {
        $this->aFee('2026-03-10');
        [$line] = $this->bankSays(['260312', 3_000, 'DE ANA']);
        $this->paid(2_500, '2026-03-10');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame([$line], $this->pendingLines());

        // With another one that makes up for what is missing
        $rest = $this->anEntry(EntryKind::Income, 500, '2026-03-12', $this->bank);
        $this->matching()->match($line, [$this->theEntry()->id, $rest->id], null);
        $this->assertSame([], $this->pendingLines());

        $this->annulAtItsSource();
        $this->assertSame([$line], $this->pendingLines());
        $this->assertSame(1, app(StatementLineServiceInterface::class)->discard([$line], DiscardReason::Cancelled, null, null));
        $this->assertSame([], $this->pendingLines());
        $this->assertDatabaseCount('treasury_statement_matches', 0);
        $this->assertSame('unmatched', array_last($this->history(ChangeSubject::Entry, $rest->id))[0] ?? null);
    }

    public function test_a_match_that_adds_up_no_more_is_undone(): void
    {
        [$line, $entryId] = $this->aStaleFee();
        $undoing = $this->matching()->undoing($line);
        $this->assertSame([null, 1], [$undoing->entered, $undoing->matched]);

        $this->matching()->undo($line, $undoing->fingerprint, null);
        $this->assertDatabaseCount('treasury_statement_matches', 0);
        // Free for the line it really is
        $this->bankSays(['260313', 2_500, 'LA DE VERDAD']);
        $this->assertSame($entryId, TreasuryStatementMatchModel::query()->sole()->entry_id);
    }

    public function test_what_it_went_with_is_offered_again_first(): void
    {
        [$line, $entryId] = $this->aStaleFee();
        $this->anEntry(EntryKind::Income, 3_000, '2026-03-12', $this->bank);

        $this->assertSame($entryId, $this->matching()->offered($line)[0]->entryId);
    }

    public function test_a_line_whose_match_adds_up_no_more_may_still_be_written(): void
    {
        [$line, $entryId] = $this->aStaleFee();
        $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Income, 'Donativo', $this->usual('Donaciones')), null);

        $this->assertSame([], $this->pendingLines());
        $this->assertDatabaseHas('treasury_entries', ['id' => $entryId]);
        $this->assertContains(['unmatched', null, ['statement_on: 2026-03-12 → -']], $this->history(ChangeSubject::Entry, $entryId));
    }

    public function test_several_leave_out_those_that_may_be_in_the_ledger_already(): void
    {
        $this->anEntry(cents: 700, on: '2026-03-05', accountId: $this->bank);
        [$stale] = $this->aStaleFee();
        [$out, $like] = $this->bankSays(['260304', -100, 'COMISION'], ['260304', -700, 'QUIZA YA ESTA']);
        $this->assertSame(1, $this->matching()->enterMany([$out, $like], new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local')), null));
        $this->assertSame(0, $this->matching()->enterMany([$stale], new StatementEntryDTO(EntryKind::Income, null, $this->usual('Donaciones')), null));

        $this->assertSame([$like, $stale], $this->pendingLines());
    }

    public function test_the_night_never_undoes_what_somebody_matched(): void
    {
        $this->aFee('2026-03-10');
        $rest = $this->anEntry(EntryKind::Income, 500, '2026-03-12', $this->bank);
        [$line] = $this->bankSays(['260312', 3_500, 'DE ANA']);
        $this->matching()->match($line, [$this->theEntry()->id, $rest->id], null);
        $this->paid(2_500, '2026-03-10');
        $this->announce(PaymentNotice::Changed);
        // One that would go with it by itself if nobody had said anything
        $this->paid(3_500, '2026-03-11', id: '0197b1f0-0000-7000-8000-000000000002');
        $this->announce(PaymentNotice::Recorded, '0197b1f0-0000-7000-8000-000000000002');

        $this->assertSame(0, $this->matching()->matchFees());
        $this->assertSame(0, $this->matching()->matchSuggested([$line], null));
        $this->assertDatabaseCount('treasury_statement_matches', 2);
    }

    public function test_a_fee_out_of_its_day_never_goes_by_itself(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $this->approved($this->year);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->followPayments();
        // Of the year already approved: the ledger has it on the first day of the open one
        $this->paid(3_000, '2026-03-10');
        $this->announce(PaymentNotice::Recorded);
        $this->assertSame('2027-01-01', $this->theEntry()->occurred_on->format('Y-m-d'));
        $this->travelTo('2027-02-10 10:00:00');
        $this->importFile($this->bank, $this->norma43($this->norma43Account([['270102', 3_000, 'DE LUIS']], from: '270101', to: '270131')), fileAccount: 0);

        $this->assertCount(1, $this->pendingLines());
        $this->assertCount(1, $this->suggestedFor($this->pendingLines()[0]));
    }

    public function test_an_entry_deleted_puts_back_even_a_line_of_a_closed_year(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $this->importFile($this->bank, $this->norma43($this->norma43Account([['261230', -1_000, 'UNO']], from: '261201', to: '261231')), fileAccount: 0);
        [$line] = $this->pendingLines();
        app(FiscalYearServiceInterface::class)->openNext(null);
        $entry = $this->anEntry(cents: 1_000, on: '2027-01-02', accountId: $this->bank);
        $this->matching()->match($line, [$entry->id], null);
        $this->closed($this->year);

        // The entry is of the open year, which is corrected as ever; the line waits for its own
        $this->deleteEntry($entry->id);
        $this->assertSame([$line], $this->pendingLines());
        $this->assertRefused(StatementRefusal::YearNotOpen, fn () => $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Expense, 'Uno', $this->usual('Alquiler del local')), null));
    }

    public function test_what_is_offered_asks_the_same_whatever_there_is(): void
    {
        [$line] = $this->bankSays(['260312', 9_000, 'DE ANA']);
        $this->followPayments();
        $count = function () use ($line): int {
            $queries = 0;
            DB::listen(static function () use (&$queries): void {
                $queries++;
            });
            $this->matching()->offered($line);

            return $queries;
        };

        foreach (range(1, 12) as $n) {
            $id = sprintf('0197b1f0-0000-7000-8000-%012d', $n);
            $this->paid(1_000 + $n, '2026-03-10', id: $id);
            $this->announce(PaymentNotice::Recorded, $id);
        }

        $this->assertLessThanOrEqual(12, $count());
        $this->assertCount(12, $this->matching()->offered($line));
    }

    public function test_one_dealt_with_is_not_discarded_nor_one_discarded_dealt_with(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        [$settled, $discarded] = $this->bankSays(['260304', -1_000, 'UNO'], ['260304', -900, 'DOS']);
        $this->matching()->match($settled, [$entry->id], null);

        $this->assertSame(1, app(StatementLineServiceInterface::class)->discard([$settled, $discarded], DiscardReason::Repeated, null, null));
        $this->assertRefused(StatementRefusal::NotPending, fn () => $this->matching()->enter($discarded, new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local')), null));
    }

    public function test_undoing_an_import_takes_what_was_written_from_it_and_leaves_the_rest(): void
    {
        $there = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        [$matched, $entered] = $this->bankSays(['260304', -1_000, 'UNO'], ['260305', -900, 'DOS'], ['260306', -800, 'TRES']);
        $this->matching()->match($matched, [$there->id], null);
        $written = $this->matching()->enter($entered, new StatementEntryDTO(EntryKind::Expense, 'Dos', $this->usual('Alquiler del local')), null);
        $imports = app(StatementImportServiceInterface::class);
        $id = TreasuryStatementImportModel::query()->sole()->id;
        $undoing = $imports->undoing($id);
        $this->assertSame([3, 1, 1], [$undoing->lines, $undoing->matched, $undoing->entered]);

        $this->editEntry($written->id, $this->entryData(cents: 900, on: '2026-03-05', accountId: $this->bank, concept: 'Otro'));
        $this->assertRefused(StatementRefusal::ChangedMeanwhile, fn () => $imports->undo($id, $undoing->fingerprint, null));

        $imports->undo($id, $imports->undoing($id)->fingerprint, null);
        $this->assertSame([$there->id], TreasuryEntryModel::query()->pluck('id')->all());
        $this->assertDatabaseCount('treasury_statement_lines', 0);
        $this->assertSame('unmatched', $this->history(ChangeSubject::Entry, $there->id)[2][0]);
    }

    public function test_an_import_with_something_written_in_a_year_already_approved_stays_whole(): void
    {
        [$line] = $this->bankSays(['260305', -900, 'DOS']);
        $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Expense, 'La del local', $this->usual('Alquiler del local')), null);
        $this->travelTo('2027-02-01 10:00:00');
        $this->approved($this->year);

        $this->assertRefused(StatementRefusal::ApprovedYear, fn () => $this->undoTheImport());
        $this->assertDatabaseCount('treasury_statement_lines', 1);
    }

    public function test_an_import_with_something_matched_in_a_year_not_open_stays_whole(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->bank);
        [$line] = $this->bankSays(['260304', -1_000, 'UNO'], ['260305', -900, 'DOS']);
        $this->matching()->match($line, [$entry->id], null);
        $this->travelTo('2027-02-01 10:00:00');
        $this->closed($this->year);

        $this->assertRefused(StatementRefusal::SettledInClosedYear, fn () => $this->undoTheImport());
        $this->assertDatabaseCount('treasury_statement_matches', 1);
        $this->reopenYear($this->year->id);
        $this->undoTheImport();
        $this->assertDatabaseCount('treasury_statement_lines', 0);
    }

    public function test_an_import_whose_entry_a_grant_does_not_let_go_stays_whole(): void
    {
        $grant = $this->aGrant();
        [$line] = $this->bankSays(['260305', -900, 'DOS']);
        $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Expense, 'La de la subvención', $this->usual('Alquiler del local'), grants: new GrantShareList([$this->share($grant, GrantShareKind::Spent, 900)])), null);
        TreasuryGrantModel::query()->whereKey($grant->id)->update(['status' => GrantStatus::Closed->value]);

        $refused = $this->assertRefused(StatementRefusal::EntryStays, fn () => $this->undoTheImport());
        $this->assertSame('La de la subvención', $refused->name);
        $this->assertDatabaseCount('treasury_statement_lines', 1);
    }

    public function test_texts_are_forgotten_once_the_year_is_approved(): void
    {
        [$settled, $discarded, $pending] = $this->bankSays(['260304', -1_000, 'UNO'], ['260305', -900, 'DOS'], ['260306', -800, 'TRES']);
        $this->matching()->enter($settled, new StatementEntryDTO(EntryKind::Expense, 'Uno', $this->usual('Alquiler del local')), null);
        app(StatementLineServiceInterface::class)->discard([$discarded], DiscardReason::Other, 'La devolvió Ana', null);
        LookOverStatementsJob::dispatchSync();
        $this->assertSame(3, TreasuryStatementLineModel::query()->whereNotNull('text')->count());

        $this->travelTo('2027-02-01 10:00:00');
        $this->approved($this->year);
        LookOverStatementsJob::dispatchSync();
        $this->assertSame([$pending], TreasuryStatementLineModel::query()->whereNotNull('text')->pluck('id')->all());
        $line = TreasuryStatementLineModel::query()->findOrFail($discarded);
        $this->assertSame([DiscardReason::Other->value, null], [$line->discard_reason, $line->discard_note]);
    }

    public function test_the_text_of_a_line_nobody_dealt_with_is_forgotten_with_the_next_year(): void
    {
        [$pending] = $this->bankSays(['260306', -800, 'TRES']);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-02-01 10:00:00');
        $this->approved($this->year);
        $this->travelTo('2028-02-01 10:00:00');
        $this->closed($next);
        LookOverStatementsJob::dispatchSync();
        $this->assertSame('TRES', TreasuryStatementLineModel::query()->findOrFail($pending)->text);

        $this->approveYear($next->id);
        LookOverStatementsJob::dispatchSync();
        $this->assertNull(TreasuryStatementLineModel::query()->findOrFail($pending)->text);
        $this->assertSame([$pending], $this->pendingLines());
    }

    public function test_the_note_of_a_line_discarded_late_is_forgotten_too(): void
    {
        [$line] = $this->bankSays(['260306', -800, 'TRES']);
        $this->travelTo('2027-02-01 10:00:00');
        $this->approved($this->year);
        app(StatementLineServiceInterface::class)->discard([$line], DiscardReason::Other, 'La devolvió Ana', null);
        LookOverStatementsJob::dispatchSync();

        $stored = TreasuryStatementLineModel::query()->findOrFail($line);
        $this->assertSame([null, null], [$stored->text, $stored->discard_note]);
    }

    public function test_the_bank_and_the_ledger_are_compared_on_the_last_day_of_the_statement(): void
    {
        $standings = app(StatementStandingsInterface::class);
        $this->assertNull($standings->of($this->bank));
        [$light, $sales] = $this->bankSays(['260304', -1_250, 'LUZ'], ['260305', 2_000, 'VENTAS']);
        $this->anEntry(cents: 5_000, on: '2026-04-02', accountId: $this->bank);

        $standing = $standings->of($this->bank);
        $this->assertSame(['2026-03-31', 10_750, 10_000, 2, 750, true], [$standing?->on->format('Y-m-d'), $standing?->bank->cents, $standing?->book->cents, $standing?->pending, $standing?->pendingSum->cents, $standing?->isExplained()]);

        $this->matching()->enter($light, new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local')), null);
        app(StatementLineServiceInterface::class)->discard([$sales], DiscardReason::Cancelled, null, null);
        $standing = $standings->of($this->bank);
        $this->assertSame([2_000, 0, false], [$standing?->difference()->cents, $standing?->pending, $standing?->isExplained()]);
    }

    public function test_whoever_closes_a_year_knows_what_waits(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'LUZ'], ['260405', 2_000, 'VENTAS'], ['260406', 1_000, 'OTRAS']);
        $standings = app(StatementStandingsInterface::class);

        $this->assertSame([$this->bank => 1], $standings->pendingUntil(new DateTimeImmutable('2026-03-31')));
        $this->assertSame([$this->bank => 3], $standings->pendingUntil(new DateTimeImmutable('2026-12-31')));
        app(StatementLineServiceInterface::class)->discard([$line], DiscardReason::Repeated, null, null);
        $this->assertSame([], $standings->pendingUntil(new DateTimeImmutable('2026-03-31')));
    }

    public function test_a_whole_year_of_fees_goes_with_its_lines_at_once(): void
    {
        $moves = [];

        foreach (range(1, 500) as $n) {
            $day = new DateTimeImmutable('2026-01-01')->modify('+'.($n % 150).' days');
            $this->anEntry(EntryKind::Income, 10_000 + $n, $day->format('Y-m-d'), $this->bank);
            $moves[] = [$day->format('ymd'), 10_000 + $n, 'CUOTA '.$n];
        }

        $lines = $this->bankSays(...$moves);
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        $this->assertCount(500, $this->matching()->suggested());
        $this->assertLessThan(15, $queries, 'Whatever the lines and the entries');
        $this->assertSame(200, $this->matching()->matchSuggested(array_slice($lines, 0, 200), null));
        $this->assertCount(300, $this->pendingLines());
    }

    private function matching(): StatementMatchServiceInterface
    {
        return app(StatementMatchServiceInterface::class);
    }

    /**
     * @param  array{string, int, string}  ...$moves
     * @return list<string> the id of each line
     */
    private function bankSays(array ...$moves): array
    {
        return $this->says($this->bank, ...$moves);
    }

    /**
     * @param  array{string, int, string}  ...$moves
     * @return list<string>
     */
    private function says(string $accountId, array ...$moves): array
    {
        $had = TreasuryStatementLineModel::query()->pluck('id')->all();
        // The bank account has no IBAN here, so somebody says it is that one of the file
        $this->importFile($accountId, $this->norma43($this->norma43Account(array_values($moves), but: $accountId === $this->bank ? [] : ['account' => '210008131023456789'])), fileAccount: 0);

        return array_values(TreasuryStatementLineModel::query()->whereKeyNot($had)->orderBy('position')->pluck('id')->all());
    }

    private function aFee(string $on): void
    {
        $this->followPayments();
        $this->paid(3_000, $on, PaymentMethod::BankTransfer);
        $this->announce(PaymentNotice::Recorded);
    }

    /**
     * A fee that went with its line by itself, and says something else since
     *
     * @return array{string, string} the line and the entry
     */
    private function aStaleFee(): array
    {
        $this->aFee('2026-03-10');
        [$line] = $this->bankSays(['260312', 3_000, 'DE ANA']);
        $this->paid(2_500, '2026-03-10');
        $this->announce(PaymentNotice::Changed);

        return [$line, $this->theEntry()->id];
    }

    /**
     * An expense of the year now closed, as if it had been written before
     */
    private function anEntryBefore(int $cents): string
    {
        $this->reopenYear($this->year->id);
        $id = $this->anEntry(cents: $cents, on: '2026-03-06', accountId: $this->bank)->id;
        $this->closed($this->year);

        return $id;
    }

    private function undoTheImport(): void
    {
        $imports = app(StatementImportServiceInterface::class);
        $id = TreasuryStatementImportModel::query()->sole()->id;
        $imports->undo($id, $imports->undoing($id)->fingerprint, null);
    }

    private function undo(string $lineId): void
    {
        $this->matching()->undo($lineId, $this->matching()->undoing($lineId)->fingerprint, null);
    }

    /**
     * @return list<string>
     */
    private function suggestedFor(string $lineId): array
    {
        return array_map(static fn (StatementCandidateDTO $candidate): string => $candidate->entryId, $this->matching()->suggestions([$lineId])[$lineId]);
    }

    /**
     * @return list<string> by day
     */
    private function pendingLines(): array
    {
        return array_values(TreasuryStatementLineModel::query()->pending()->orderBy('occurred_on')->orderBy('position')->pluck('id')->all());
    }

    /**
     * @param  callable(): mixed  $do
     */
    private function assertRefused(StatementRefusal $reason, callable $do): StatementRefusedException
    {
        try {
            $do();
        } catch (StatementRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);

            return $refused;
        }

        $this->fail('It is not refused as '.$reason->value);
    }
}
