<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\StatementCandidateDTO;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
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
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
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
        $this->assertRefused(StatementRefusal::TooMany, fn () => $this->matching()->enterMany(array_fill(0, 201, $in), $data, null));
    }

    public function test_what_was_said_of_the_last_one_like_it_is_proposed(): void
    {
        $activity = $this->anActivity();
        $category = $this->aCategory('Luz');
        [$march, $april, $refund] = $this->bankSays(['260304', -1_250, 'Recibo luz'], ['260404', -1_400, 'RECIBO  LUZ'], ['260405', 1_400, 'RECIBO LUZ']);
        $this->assertNull($this->matching()->lastTime($april));
        $this->matching()->enter($march, new StatementEntryDTO(EntryKind::Expense, 'Luz', $category->id, activityId: $activity->id, counterparty: 'Eléctrica'), null);

        $said = $this->matching()->lastTime($april);
        $this->assertSame(['Luz', $category->id, $activity->id, 'Eléctrica'], [$said?->concept, $said?->categoryId, $said?->activityId, $said?->counterparty]);
        $this->assertNull($this->matching()->lastTime($refund), 'Money the other way is something else');

        $this->editCategory($category->id, new CategoryDataDTO('Luz', CategoryType::Expense, ModelLine::OtherCosts, isActive: false));
        app(ActivityServiceInterface::class)->archive($activity->id, null);
        $said = $this->matching()->lastTime($april);
        $this->assertSame(['Luz', null, null], [$said?->concept, $said?->categoryId, $said?->activityId]);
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
        $this->assertRefused(StatementRefusal::YearNotOpen, fn () => $this->undo($matched));
        app(FiscalYearServiceInterface::class)->reopen($this->year->id);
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
        $this->assertRefused(StatementRefusal::ChangedMeanwhile, fn () => $this->matching()->undo($line, $undoing->fingerprint, null));
    }

    public function test_undoing_one_whose_entry_changed_since_is_refused(): void
    {
        [$line] = $this->bankSays(['260304', -1_000, 'UNO']);
        $entry = $this->matching()->enter($line, new StatementEntryDTO(EntryKind::Expense, null, $this->usual('Alquiler del local')), null);
        $read = $this->matching()->undoing($line)->fingerprint;
        $this->editEntry($entry->id, $this->entryData(cents: 1_000, on: '2026-03-04', accountId: $this->bank, concept: 'Otro'));

        $this->assertRefused(StatementRefusal::ChangedMeanwhile, fn () => $this->matching()->undo($line, $read, null));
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
        $imports = app(StatementImportServiceInterface::class);
        $id = TreasuryStatementImportModel::query()->sole()->id;

        $refused = $this->assertRefused(StatementRefusal::EntryStays, fn () => $imports->undo($id, $imports->undoing($id)->fingerprint, null));
        $this->assertSame('La del local', $refused->name);
        $this->assertDatabaseCount('treasury_statement_lines', 1);
    }

    public function test_texts_are_forgotten_once_the_year_is_approved(): void
    {
        [$settled, $discarded, $pending] = $this->bankSays(['260304', -1_000, 'UNO'], ['260305', -900, 'DOS'], ['260306', -800, 'TRES']);
        $this->matching()->enter($settled, new StatementEntryDTO(EntryKind::Expense, 'Uno', $this->usual('Alquiler del local')), null);
        app(StatementLineServiceInterface::class)->discard([$discarded], DiscardReason::Repeated, null, null);
        LookOverStatementsJob::dispatchSync();
        $this->assertSame(3, TreasuryStatementLineModel::query()->whereNotNull('text')->count());

        $this->travelTo('2027-02-01 10:00:00');
        $this->approved($this->year);
        LookOverStatementsJob::dispatchSync();
        $this->assertSame([$pending], TreasuryStatementLineModel::query()->whereNotNull('text')->pluck('id')->all());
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
