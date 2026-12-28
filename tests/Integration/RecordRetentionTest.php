<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\RecordRetentionInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Infrastructure\Services\RecordRetention;
use Modules\Treasury\Jobs\ForgetOldRecordsJob;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\KeepsVoucherArchives;
use Modules\Treasury\Tests\Support\SpendsGrants;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * Who paid or was paid, the notes and the vouchers go once the site's period is over, counted from the
 * day their accounts were approved, and nothing else of the books does (treasury#39)
 */
final class RecordRetentionTest extends ModuleTestCase
{
    use CreatesTreasury;
    use ImportsStatements;
    use KeepsVoucherArchives;
    use SpendsGrants;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->year = $this->firstYear();
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 6));
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();
        parent::tearDown();
    }

    public function test_who_was_paid_the_notes_and_the_vouchers_go_and_the_rest_stays(): void
    {
        $file = $this->aFile();
        $entry = $this->paidTo('Ana Pérez', 'Llamar al 600 000 000', [
            new Voucher(null, 'https://example.org/f.pdf', 'F-1', new DateTimeImmutable('2026-03-01'), 'B12345674', $file),
            new Voucher(null, 'https://example.org/g.pdf'),
        ]);
        $this->approvedOn('2027-03-01 10:00:00');
        $before = $this->withoutWhatGoes($entry);
        $accounts = $this->accounts();

        $this->travelTo('2033-03-01 10:00:01');
        ForgetOldRecordsJob::dispatchSync();

        $row = $this->row($entry);
        $this->assertSame([null, null, 2], [$row->counterparty, $row->notes, $row->forgotten_vouchers]);
        $this->assertSame('2033-03-01', $row->forgotten_at?->format('Y-m-d'));
        $this->assertDatabaseCount('treasury_vouchers', 0);
        $this->assertSame([$file->path], $this->store()->released);
        $this->assertSame($before, $this->withoutWhatGoes($entry));
        $this->assertSame($accounts, $this->accounts());
        // It is still an entry the ledger can read
        $this->assertSame('Un apunte', app(EntryRepositoryInterface::class)->find($entry->id)?->concept);
    }

    public function test_it_counts_from_the_moment_the_accounts_were_approved_in_the_site(): void
    {
        $entry = $this->paidTo('Ana Pérez');
        $this->approvedOn('2027-03-01 10:00:00');
        // Said to be approved long before: what counts is when it was written down here
        DB::table('treasury_annual_accounts')->update(['assembly_on' => '2027-01-02']);

        $this->travelTo('2033-03-01 10:00:00');
        $this->assertSame(0, $this->forget());
        $this->assertSame('Ana Pérez', $this->row($entry)->counterparty);

        $this->travelTo('2033-03-01 10:00:01');
        $this->assertSame(1, $this->forget());
        $this->assertNull($this->row($entry)->counterparty);
        $this->assertSame(0, $this->forget(), 'Once and no more');
    }

    public function test_each_year_goes_by_its_own_approval_and_one_that_is_not_approved_never_goes(): void
    {
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $first = $this->paidTo('Primera');
        $this->travelTo('2028-02-01 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $second = $this->paidTo('Segunda', on: '2027-05-01');
        $third = $this->paidTo('Tercera', on: '2028-01-05');
        $this->approvedOn('2028-02-01 10:00:00');
        $this->travelTo('2029-02-01 10:00:00');
        $this->approved($next);

        $this->travelTo('2034-06-01 10:00:00');
        $this->forget();
        $this->assertSame([null, 'Segunda', 'Tercera'], $this->counterparties($first, $second, $third));

        $this->travelTo('2060-06-01 10:00:00');
        $this->forget();
        $this->assertSame([null, null, 'Tercera'], $this->counterparties($first, $second, $third));
    }

    /**
     * @return array<string, array{FakeRetentionPolicy}>
     */
    public static function noPeriod(): array
    {
        return [
            'switched off' => [FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountingRecords)],
            'cannot be read' => [FakeRetentionPolicy::failing()],
        ];
    }

    #[DataProvider('noPeriod')]
    public function test_nothing_goes_without_a_period(FakeRetentionPolicy $policy): void
    {
        $entry = $this->paidTo('Ana Pérez', 'Notas', [$this->withFile()]);
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2060-01-01 10:00:00');
        $this->keptFor($policy);

        $this->assertSame(0, $this->forget());

        $this->assertSame(['Ana Pérez', 'Notas', null], [$this->row($entry)->counterparty, $this->row($entry)->notes, $this->row($entry)->forgotten_at]);
        $this->assertDatabaseCount('treasury_vouchers', 1);
        $this->assertSame([], $this->store()->released);
        $this->assertNull(app(RecordRetentionInterface::class)->endsOn($this->year->id));
    }

    public function test_the_period_is_read_every_time(): void
    {
        $entry = $this->paidTo('Ana Pérez');
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2034-01-01 10:00:00');
        $retention = app(RecordRetentionInterface::class);
        $this->keptFor(FakeRetentionPolicy::defaults());
        $this->assertSame(0, app(RecordRetentionInterface::class)->forgetOld());

        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 6));
        app(RecordRetentionInterface::class)->forgetOld();
        $this->assertNull($this->row($entry)->counterparty);
        $this->assertSame(0, $retention->forgetOld());
    }

    /** A reversal has to say why, so something is left in its place */
    public function test_a_reversal_keeps_a_mark_where_its_notes_were(): void
    {
        $entry = $this->paidTo('Ana Pérez');
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approvedOn('2027-03-01 10:00:00');
        $reversal = $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-02-01'), Money::fromCents(1_000), 'Contraasiento', 'Ana lo devolvió'));
        $this->travelTo('2028-03-01 10:00:00');
        $this->approved($next);

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();

        $this->assertSame('[texto borrado al acabar su plazo]', $this->row($reversal)->notes);
        $this->assertNull($this->row($reversal)->counterparty);
        $this->assertTrue(app(EntryRepositoryInterface::class)->find($reversal->id)?->isReversal());
    }

    /**
     * Status of the grant, last day to justify it, last day to run, and whether what it paid for goes
     *
     * @return array<string, array{GrantStatus, string|null, string|null, bool}>
     */
    public static function grants(): array
    {
        return [
            'still open' => [GrantStatus::Granted, '2026-12-31', null, false],
            'justified and not closed' => [GrantStatus::Justified, '2026-12-31', null, false],
            'closed, justified long ago' => [GrantStatus::Closed, '2029-12-31', null, true],
            'closed, its last day is not old enough' => [GrantStatus::Closed, '2030-01-01', null, false],
            'closed, with no day to justify it' => [GrantStatus::Closed, null, '2030-01-01', false],
            'closed, with no day to justify it, run long ago' => [GrantStatus::Closed, null, '2029-12-31', true],
            'closed, with no day but the one it was granted on' => [GrantStatus::Closed, null, null, true],
            'closed, granted not long ago' => [GrantStatus::Closed, null, null, false, '2030-01-01'],
        ];
    }

    #[DataProvider('grants')]
    public function test_what_a_grant_pays_for_waits_for_it(GrantStatus $status, ?string $justifyBy, ?string $runsUntil, bool $goes, string $grantedOn = '2026-02-01'): void
    {
        $day = static fn (?string $day): ?DateTimeImmutable => $day === null ? null : new DateTimeImmutable($day);
        $grant = $this->aGrant();
        $spent = $this->spent($grant, 1_000, vouchers: [$this->withFile()], creditor: 'Imprenta Ruiz');
        // Its account tells every expense of the activity, also what it does not pay for
        $ofActivity = $this->spent($grant, 2_000, shared: 0, creditor: 'Bar Pepe');
        $other = $this->paidTo('Ana Pérez');
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2036-01-01 10:00:00');
        $this->closeGrant($grant->id, $this->grantData($grant->activityId, $status, ['justifyBy' => $day($justifyBy), 'runsUntil' => $day($runsUntil), 'grantedOn' => $day($grantedOn)]));

        $this->forget();

        $this->assertSame($goes ? [null, null, null] : ['Imprenta Ruiz', 'Bar Pepe', null], $this->counterparties($spent, $ofActivity, $other));
        $this->assertDatabaseCount('treasury_vouchers', $goes ? 0 : 1);
    }

    /** Its account tells it too, though it is not of its activity */
    public function test_what_a_grant_pays_for_of_another_activity_waits_for_it_too(): void
    {
        $grant = $this->aGrant();
        $shared = $this->entered($this->entryData(categoryId: $this->usual('Premios en especie'), counterparty: 'Imprenta Ruiz', activityId: $this->anActivity('Otra')->id, grants: [$this->share($grant, GrantShareKind::Spent, 500)]));
        $this->approvedOn('2027-03-01 10:00:00');

        $this->travelTo('2060-01-01 10:00:00');
        $this->forget();
        $this->assertSame('Imprenta Ruiz', $this->row($shared)->counterparty);
    }

    public function test_what_settled_something_pending_of_a_grant_waits_for_it_too(): void
    {
        $grant = $this->aGrant();
        $pending = $this->aPending($this->year, PendingDirection::Payable, 2_000, activityId: $grant->activityId, grantId: $grant->id);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-02-15 10:00:00');
        $paid = app(EntryServiceInterface::class)->create(
            $this->entryData(cents: 3_000, on: '2027-02-01', categoryId: $this->usual('Suministros'), counterparty: 'Luz SA', settles: $pending->id),
            new VoucherList,
            null,
        );
        $this->approvedOn('2027-03-01 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2028-03-01 10:00:00');
        $this->approveNext(2);
        $this->reverse($paid->id, new ReversalDataDTO(new DateTimeImmutable('2028-02-01'), Money::fromCents(2_000), 'Contraasiento', 'Luz SA lo devolvió'));
        // What was pending is undone already: this one only undoes what was paid over it
        $rest = $this->reverse($paid->id, new ReversalDataDTO(new DateTimeImmutable('2028-02-01'), Money::fromCents(1_000), 'Contraasiento', 'Luz SA devolvió el resto'));
        $this->assertNull($rest->settles);
        $this->travelTo('2029-03-01 10:00:00');
        $this->approveNext(3);

        $this->travelTo('2060-01-01 10:00:00');
        $this->forget();

        $this->assertSame('Luz SA', $this->row($paid)->counterparty);
        $this->assertSame('Luz SA devolvió el resto', $this->row($rest)->notes, 'Nor does what undoes it');
    }

    public function test_a_loan_waits_until_nothing_is_left_to_pay_back(): void
    {
        $loan = $this->anEquityCategory();
        $lent = $this->moved($loan->id, EquityMovement::LoanReceived, 5_000, '2026-02-01', 'Ana Pérez');
        $cash = $this->anAccount('Caja')->id;
        $transfer = $this->entered($this->entryData(EntryKind::Transfer, toAccountId: $cash, notes: 'Se lo di a Ana'));
        $silent = $this->entered($this->entryData(EntryKind::Transfer, toAccountId: $cash));
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2036-01-01 10:00:00');

        $this->forget();
        $this->assertSame('Ana Pérez', $this->row($lent)->counterparty, 'Nobody would know who is owed');
        $this->assertSame([null, 0], [$this->row($transfer)->notes, $this->row($transfer)->forgotten_vouchers], 'It has no category, and is of no loan');
        $this->assertSame(['2036-01-01', null], [$this->row($silent)->forgotten_at?->format('Y-m-d'), $this->row($silent)->forgotten_vouchers], 'It had nothing to delete');

        $this->travelTo('2027-06-01 10:00:00');
        $this->moved($loan->id, EquityMovement::LoanRepaid, 5_000, '2027-05-01', 'Ana Pérez');
        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();
        $this->assertNull($this->row($lent)->counterparty);
    }

    public function test_the_history_forgets_the_same_and_keeps_the_rest(): void
    {
        $entry = $this->paidTo('Ana Pérez', 'Notas de Ana', [new Voucher(null, 'https://example.org/f.pdf', 'F-1', new DateTimeImmutable('2026-03-01'), 'B12345674')]);
        $this->editEntry($entry->id, $this->entryData(cents: 1_500, counterparty: 'Ana Pérez Ruiz', notes: 'Otras notas'));
        $this->replaceVouchers($entry->id, []);
        // Until the last approval nothing of the history is deleted, whatever its period says
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 6)->disabled(RetentionPeriodKey::InternalLogs));
        $this->approvedOn('2027-03-01 10:00:00');

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();

        $this->assertSame([
            ['created', null, []],
            ['updated', null, ['amount: 1000 → 1500', 'forgotten: - → -']],
            ['vouchers_updated', null, ['forgotten: - → -']],
        ], $this->history(ChangeSubject::Entry, $entry->id));
        $this->assertNothingNames('Ana', 'example.org', 'F-1', 'B12345674', 'notas');
    }

    public function test_the_history_of_an_entry_deleted_long_ago_forgets_too_and_a_recent_one_does_not(): void
    {
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 6)->disabled(RetentionPeriodKey::InternalLogs));
        $old = $this->paidTo('Ana Pérez');
        $this->deleteEntry($old->id);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2031-06-01 10:00:00');
        $recent = $this->paidTo('Luis Gil', on: '2027-06-01');
        $this->deleteEntry($recent->id);
        $this->travelTo('2031-07-01 10:00:00');
        $this->approved($next);

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();

        $this->assertNothingNames('Ana Pérez');
        $this->assertStringContainsString('Luis Gil', $this->everything());
    }

    /** However old, the history of an entry that is still in the ledger goes with it and not before */
    public function test_the_history_of_an_entry_that_waits_waits_too(): void
    {
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 6)->disabled(RetentionPeriodKey::InternalLogs));
        $grant = $this->aGrant();
        $entry = $this->spent($grant, 1_000, creditor: 'Ana Pérez');
        $this->editEntry($entry->id, $this->spending($grant, 1_000, 1_000, 'Dados', 'Luis Gil'));
        $this->approvedOn('2027-03-01 10:00:00');

        $this->travelTo('2060-01-01 10:00:00');
        $this->forget();

        $this->assertContains('counterparty: Ana Pérez → Luis Gil', $this->history(ChangeSubject::Entry, $entry->id)[1][2]);
    }

    public function test_what_was_deleted_after_the_last_approval_waits_for_the_next(): void
    {
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 6)->disabled(RetentionPeriodKey::InternalLogs));
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2027-06-01 10:00:00');
        $this->deleteEntry($this->paidTo('Luis Gil', on: '2027-05-01')->id);

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();
        $this->assertStringContainsString('Luis Gil', $this->everything());

        $this->approved($next);
        $this->forget();
        $this->assertNothingNames('Luis Gil');
    }

    public function test_the_zip_with_the_vouchers_of_a_grant_goes_with_them(): void
    {
        $grant = $this->aGrant();
        $this->spent($grant, 1_000, vouchers: [$this->withFile()], creditor: 'Imprenta Ruiz');
        $this->approvedOn('2027-03-01 10:00:00');
        $this->closeGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));
        $this->travelTo('2036-01-01 10:00:00');
        app(VoucherArchivesInterface::class)->request($grant->id, null);
        $this->assertCount(1, $this->archiveFiles());

        $this->forget();

        $this->assertSame([], $this->archiveFiles());
        $this->assertDatabaseCount('treasury_voucher_archives', 0);
    }

    /** The text of a line nobody dealt with waits for the next year to be approved, which may never come */
    public function test_the_texts_of_the_bank_nobody_dealt_with_go_too(): void
    {
        $bank = (string) TreasuryAccountModel::query()->value('id');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-02-10 10:00:00');
        $this->importFile($bank, $this->norma43($this->norma43Account([['261231', -500, 'BIZUM DE ANA PEREZ'], ['270101', -700, 'BIZUM DE LUIS GIL']], from: '261201', to: '270131')), fileAccount: 0);
        $lines = static fn (): array => TreasuryStatementLineModel::query()->orderBy('occurred_on')->get()->map(static fn (TreasuryStatementLineModel $line): array => [$line->text, $line->discard_note])->all();
        app(StatementLineServiceInterface::class)->discard(array_values(TreasuryStatementLineModel::query()->pluck('id')->all()), DiscardReason::Other, 'De la cena', null);
        $this->approvedOn('2027-03-01 10:00:00');

        $this->travelTo('2033-02-01 10:00:00');
        $this->forget();
        $this->assertSame([['BIZUM DE ANA PEREZ', 'De la cena'], ['BIZUM DE LUIS GIL', 'De la cena']], $lines());

        $this->travelTo('2033-04-01 10:00:00');
        $this->forget();
        $this->assertSame([[null, null], ['BIZUM DE LUIS GIL', 'De la cena']], $lines(), 'Nobody has approved the next year');
    }

    public function test_what_never_got_in_goes_up_to_the_last_year_that_is_over(): void
    {
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->waitingWithOneOf('2027-12-31');
        $this->travelTo('2028-01-10 10:00:00');
        $this->importFile((string) TreasuryAccountModel::query()->value('id'), $this->norma43($this->norma43Account([['260305', -500, 'BIZUM DE ANA PEREZ'], ['271231', -700, 'BIZUM DE LUIS GIL']], from: '260301', to: '271231')), fileAccount: 0);
        $this->approvedOn('2028-02-01 10:00:00');
        $this->approved($next);
        $this->assertSame(2, TreasuryStatementLineModel::query()->whereNotNull('text')->count());

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();

        $this->assertSame(0, TreasuryStatementLineModel::query()->whereNotNull('text')->count());
        $this->assertDatabaseCount('treasury_vouchers', 0);
    }

    /**
     * What an entry settles is of the books, so undoing it goes on by the same rule once its data went
     */
    public function test_what_was_given_back_of_a_grant_is_undone_as_always_once_its_data_went(): void
    {
        $this->correct($this->opening([$this->entryData()->accountId => 100_000], pendings: [$this->pending(PendingDirection::Payable, 'Sin gastar', 50_000)]));
        $pending = TreasuryPendingModel::query()->where('concept', 'Sin gastar')->sole()->id;
        // 400 € of the 500 € that are pending were left of it
        $activity = $this->anActivity()->id;
        $data = fn (GrantStatus $status): GrantDataDTO => $this->grantData($activity, $status, ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'justifyBy' => new DateTimeImmutable('2026-12-31'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents(60_000))]);
        $grant = app(GrantServiceInterface::class)->create($data(GrantStatus::Granted), null);
        $back = fn (int $cents, string $on, ?string $notes = null): EntryDataDTO => $this->entryData(cents: $cents, on: $on, categoryId: $this->usual('Reintegro de subvenciones'), counterparty: 'Ayuntamiento', notes: $notes, grants: [$this->share($grant, GrantShareKind::Repaid, $cents)], settles: $pending);
        $first = $this->entered($back(10_000, '2026-03-01'));
        $this->approvedOn('2027-03-01 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->closeGrant($grant->id, $data(GrantStatus::Closed));

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();
        $this->assertNotNull($this->row($first)->forgotten_at);
        $this->editGrant($grant->id, $data(GrantStatus::Granted));

        $undone = $this->reverse($first->id, new ReversalDataDTO(new DateTimeImmutable('2027-04-01'), Money::fromCents(10_000), 'Contraasiento', 'Error'));
        $this->assertSame(50_000, $this->leftOf($pending));
        $this->editEntry($undone->id, $back(5_000, '2027-04-01', 'Error'));
        $this->assertSame(45_000, $this->leftOf($pending));

        // All that was left is given back, so nothing of it is undone any less
        $this->assertSame(35_000, $this->entered($back(40_000, '2027-04-02'))->settles?->amount->cents);
        foreach ([fn () => $this->deleteEntry($undone->id), fn (): Entry => $this->editEntry($undone->id, $back(1_000, '2027-04-01', 'Error'))] as $change) {
            try {
                $change();
                $this->fail('It settled what is of others');
            } catch (EntryRefusedException $refused) {
                $this->assertSame(EntryRefusal::SettlesOfOthers, $refused->reason);
            }
        }

        $this->assertSame(10_000, $this->leftOf($pending));
    }

    public function test_an_entry_whose_data_went_takes_no_more_vouchers(): void
    {
        $entry = $this->paidTo('Ana Pérez', vouchers: [$this->withFile()]);
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();

        try {
            $this->replaceVouchers($entry->id, [new Voucher(null, 'https://example.org/otra.pdf')]);
            $this->fail('It took one');
        } catch (EntryRefusedException $refused) {
            $this->assertSame(EntryRefusal::Forgotten, $refused->reason);
        }

        $this->assertDatabaseCount('treasury_vouchers', 0);
    }

    /** Its waiting copy is of a year that is over too */
    public function test_vouchers_that_wait_with_their_payment_go_with_the_year_of_its_day(): void
    {
        $this->waitingWithOneOf('2026-12-31');
        $this->approvedOn('2027-03-01 10:00:00');

        $this->travelTo('2033-02-01 10:00:00');
        $this->forget();
        $this->assertDatabaseCount('treasury_vouchers', 1);

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();
        $this->assertDatabaseCount('treasury_vouchers', 0);
        $this->assertCount(1, $this->store()->released);
    }

    /**
     * The day of the payment, the moment its vouchers began to wait and whether they go
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function waiting(): array
    {
        return [
            'of before the first year' => ['2024-12-31', '2026-06-15 10:00:00', true],
            'of a year nobody approved' => ['2027-01-01', '2026-06-15 10:00:00', false],
            'of an old day, waiting for as long as the period' => ['2026-05-01', '2029-12-31 23:00:00', true],
            'of an old day, waiting since not so long ago' => ['2026-05-01', '2030-01-02 10:00:00', false],
        ];
    }

    #[DataProvider('waiting')]
    public function test_vouchers_wait_with_their_payment_for_as_long_as_the_period(string $paidOn, string $since, bool $goes): void
    {
        $this->waitingWithOneOf($paidOn);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approvedOn('2027-03-01 10:00:00');
        DB::table('treasury_vouchers')->update(['updated_at' => $since]);

        $this->travelTo('2036-01-01 10:00:00');
        $this->forget();

        $this->assertDatabaseCount('treasury_vouchers', $goes ? 0 : 1);
        $this->assertCount($goes ? 1 : 0, $this->store()->released);
    }

    public function test_they_go_however_many_there_are_and_the_log_only_says_how_many(): void
    {
        $entry = $this->paidTo('Ana Pérez');
        $row = (array) DB::table('treasury_entries')->where('id', $entry->id)->first();
        foreach (array_chunk(range(1, RecordRetention::BATCH + 1), 50) as $some) {
            DB::table('treasury_entries')->insert(array_map(static fn (): array => [...$row, 'id' => (string) str()->uuid7()], $some));
        }
        $this->approvedOn('2027-03-01 10:00:00');
        $this->travelTo('2036-01-01 10:00:00');
        $log = Log::spy();

        $this->assertSame(RecordRetention::BATCH + 2, $this->forget());

        $this->assertDatabaseMissing('treasury_entries', ['counterparty' => 'Ana Pérez']);
        $log->shouldHaveReceived('info')->once()->with('Suppliers and vouchers of the treasury deleted at the end of their period', ['entries' => RecordRetention::BATCH + 2]);
    }

    public function test_it_says_until_when_a_year_keeps_them(): void
    {
        $retention = app(RecordRetentionInterface::class);
        $this->assertNull($retention->endsOn($this->year->id));

        $this->approvedOn('2028-02-29 10:00:00');
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 7));

        // Never past the month
        $this->assertSame('2035-02-28 10:00', app(RecordRetentionInterface::class)->endsOn($this->year->id)?->format('Y-m-d H:i'));
    }

    public function test_it_runs_every_night(): void
    {
        $event = array_find(app(Schedule::class)->events(), static fn (Event $event): bool => $event->description === 'treasury:records');

        $this->assertEquals(['30 5 * * *', app(TimezoneServiceInterface::class)->displayTimezone()], [$event?->expression, $event?->timezone]);
    }

    private function keptFor(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function forget(): int
    {
        return app(RecordRetentionInterface::class)->forgetOld();
    }

    private function approvedOn(string $at): void
    {
        $this->travelTo($at);
        $this->approved($this->year);
    }

    private function approveNext(int $position): void
    {
        $id = (string) DB::table('treasury_fiscal_years')->where('position', $position)->value('id');
        $this->closeYear($id);
        $this->approveYear($id);
    }

    /**
     * A file that waits with a payment of that day, in no entry
     */
    private function waitingWithOneOf(string $paidOn): void
    {
        $entry = $this->paidTo('Ana Pérez', vouchers: [$this->withFile()]);
        $payment = (string) str()->uuid7();
        DB::table('treasury_payments')->insert(['id' => $payment, 'source_type' => 'memberships.fee', 'source_id' => 'x', 'state' => 'waiting', 'amount_cents' => 1_000, 'paid_on' => $paidOn]);
        TreasuryVoucherModel::query()->update(['entry_id' => null, 'payment_id' => $payment, 'left_entry_id' => $entry->id]);
    }

    /**
     * @param  list<Voucher>  $vouchers
     */
    private function paidTo(string $whom, ?string $notes = null, array $vouchers = [], string $on = '2026-03-01'): Entry
    {
        return $this->entered($this->entryData(on: $on, counterparty: $whom, notes: $notes), $vouchers);
    }

    private function moved(string $categoryId, EquityMovement $movement, int $cents, string $on, string $whom): Entry
    {
        return $this->entered($this->entryData(EntryKind::Equity, $cents, $on, categoryId: $categoryId, movement: $movement, counterparty: $whom));
    }

    /**
     * @param  list<Voucher>  $vouchers
     */
    private function entered(EntryDataDTO $data, array $vouchers = []): Entry
    {
        return app(EntryServiceInterface::class)->create($data, new VoucherList($vouchers), null);
    }

    private function row(Entry $entry): TreasuryEntryModel
    {
        return TreasuryEntryModel::query()->findOrFail($entry->id);
    }

    /**
     * @return list<string|null>
     */
    private function counterparties(Entry ...$entries): array
    {
        return array_values(array_map(fn (Entry $entry): ?string => $this->row($entry)->counterparty, $entries));
    }

    /**
     * @return array<string, mixed>
     */
    private function withoutWhatGoes(Entry $entry): array
    {
        return array_diff_key((array) DB::table('treasury_entries')->where('id', $entry->id)->first(), array_flip(['counterparty', 'notes', 'forgotten_at', 'forgotten_vouchers']));
    }

    /**
     * The stored copy, and what is shown of it
     *
     * @return array{mixed, string}
     */
    private function accounts(): array
    {
        return [DB::table('treasury_annual_accounts')->value('figures'), app(ClosingServiceInterface::class)->show($this->year->id)->fingerprint()];
    }

    private function assertNothingNames(string ...$texts): void
    {
        $everything = $this->everything();

        foreach ($texts as $text) {
            $this->assertStringNotContainsString($text, $everything);
        }
    }

    private function everything(): string
    {
        return json_encode([
            ...array_map(static fn (string $table): array => DB::table($table)->get()->all(), ['treasury_entries', 'treasury_vouchers']),
            // Read as a list: as it is stored, an accent is written with its code and no name would be found
            TreasuryChangeModel::query()->pluck('changes')->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
