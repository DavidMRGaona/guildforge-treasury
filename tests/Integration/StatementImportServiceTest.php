<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Spreadsheets\Exceptions\SpreadsheetReadException;
use App\Domain\Spreadsheets\SpreadsheetReadFailure;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\StatementFileDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\StatementImport;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\StatementFormat;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Domain\ValueObjects\StatementMove;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ImportsStatements;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

final class StatementImportServiceTest extends ModuleTestCase
{
    use CreatesTreasury;
    use ImportsStatements;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->bank = $this->anAccount('Banco', iban: self::IBAN);
        $this->year = $this->firstYear('2026-01-01', $this->opening([$this->bank->id => 10_000]));
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    public function test_a_norma_43_file_waits_beside_the_ledger(): void
    {
        $user = UserModel::factory()->create();
        $done = $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA DE ANA'], ['260304', -1_250, 'LUZ']])), actorId: $user->id);

        $this->assertSame([StatementFormat::Norma43, 2, 11_750, []], [$done->format, $done->new, $done->closing?->cents, $done->notices]);
        $this->assertSame(['2026-03-02 3000 CUOTA DE ANA', '2026-03-04 -1250 LUZ'], $this->linesOf($this->bank->id));
        $import = TreasuryStatementImportModel::query()->sole();
        $this->assertSame(['2026-03-01', '2026-03-31', 10_000, 11_750, $user->id], [$import->from_on->format('Y-m-d'), $import->to_on->format('Y-m-d'), $import->opening_cents, $import->closing_cents, $import->imported_by]);
        $this->assertSame(10_000, app(TreasuryBalancesInterface::class)->accounts()[$this->bank->id]->cents, 'None counts in the ledger');
    }

    public function test_the_history_says_what_was_imported_and_never_what_it_says(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA DE ANA']])));

        $history = $this->history(ChangeSubject::Statement, $this->bank->id);
        $this->assertSame([['created', null, ['account: - → Banco', 'statement_from: - → 2026-03-01', 'statement_to: - → 2026-03-31', 'statement_format: - → norma43', 'statement_lines: - → 1', 'statement_closing: - → 13000']]], $history);
    }

    public function test_the_same_file_again_adds_nothing(): void
    {
        $file = $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA'], ['260302', 3_000, 'CUOTA']]));
        $this->importFile($this->bank->id, $file);

        $this->assertRefused(StatementRefusal::NothingNew, fn () => $this->importFile($this->bank->id, $file));
        $this->assertCount(2, $this->linesOf($this->bank->id));
        $this->assertSame(1, TreasuryStatementImportModel::query()->count());
    }

    public function test_a_movement_out_of_the_days_of_its_header_is_known_too(): void
    {
        $file = $this->norma43($this->norma43Account([['260228', 500, 'ANTES'], ['260302', 3_000, 'CUOTA'], ['260401', 700, 'DESPUES']]));
        $this->importFile($this->bank->id, $file);

        $this->assertRefused(StatementRefusal::NothingNew, fn () => $this->importFile($this->bank->id, $file));
    }

    public function test_statements_that_overlap_add_only_what_is_new(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA'], ['260310', 3_000, 'CUOTA']])));
        // Taken out later: the tenth had one more
        $done = $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260310', 3_000, 'CUOTA'], ['260310', 3_000, 'CUOTA'], ['260320', -500, 'LUZ']], opening: 13_000, from: '260310')));

        $this->assertSame([2, 1, 0], [$done->new, $done->known, count($done->doubtful)]);
        $this->assertSame(['2026-03-02 3000 CUOTA', '2026-03-10 3000 CUOTA', '2026-03-10 3000 CUOTA', '2026-03-20 -500 LUZ'], $this->linesOf($this->bank->id));
        $this->assertNotInstanceOf(Money::class, $done->gap);
    }

    public function test_one_that_may_be_there_already_waits_saying_so(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'TRANSF. ANA']])));

        $done = $this->importFile($this->bank->id, $this->csv([['02/03/2026', 'Transferencia de Ana', '30,00', '130,00']]), $this->columns());

        $this->assertSame([1, 1], [$done->new, count($done->doubtful)]);
        $lines = TreasuryStatementLineModel::query()->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame([null, $lines[0]?->id], $lines->pluck('repeats_line_id')->all());
    }

    public function test_somebody_may_say_that_one_passed_over_is_another(): void
    {
        $rows = [['02/03/2026', 'Cuota', '30,00']];
        $header = ['Fecha', 'Concepto', 'Importe'];
        $columns = StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'amount' => ['Importe']]);
        $this->importFile($this->bank->id, $this->csv($rows, $header), $columns);

        $file = new StatementFileDTO($this->bank->id, $this->fileWith($this->csv([...$rows, ['03/03/2026', 'Luz', '-5,00']], $header)));
        $preview = $this->imports()->preview($file);
        $this->assertSame([1, [3]], [$preview->new, array_map(static fn (StatementMove $move): int => $move->row, $preview->unsure)]);

        $this->assertSame(2, $this->importFile($this->bank->id, $this->csv([...$rows, ['03/03/2026', 'Luz', '-5,00']], $header), others: [3])->new);
        $this->assertCount(3, $this->linesOf($this->bank->id));
    }

    public function test_nobody_is_asked_when_the_balance_says_it_or_the_day_is_whole(): void
    {
        $rows = [['02/03/2026', 'Cuota', '30,00', '130,00'], ['03/03/2026', 'Luz', '-5,00', '125,00'], ['04/03/2026', 'Agua', '-5,00', '120,00']];
        $this->importFile($this->bank->id, $this->csv($rows), $this->columns());
        $preview = fn (string $contents, ?StatementColumns $columns = null): array => [($seen = $this->imports()->preview(new StatementFileDTO($this->bank->id, $this->fileWith($contents), $columns)))->known, array_map(static fn (StatementMove $move): string => $move->text, $seen->unsure)];

        $this->assertSame([3, []], $preview($this->csv($rows)));
        $withoutBalance = array_map(static fn (array $row): array => array_slice($row, 0, 3), $rows);
        $this->assertSame([3, ['Cuota', 'Agua']], $preview($this->csv($withoutBalance, ['Fecha', 'Concepto', 'Importe']), StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'amount' => ['Importe']])));
    }

    public function test_one_discarded_is_not_imported_again(): void
    {
        $file = $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA']]));
        $this->importFile($this->bank->id, $file);
        app(StatementLineServiceInterface::class)->discard([TreasuryStatementLineModel::query()->sole()->id], DiscardReason::Cancelled, null, null);

        $this->assertRefused(StatementRefusal::NothingNew, fn () => $this->importFile($this->bank->id, $file));
    }

    public function test_the_text_of_the_bank_may_be_forgotten_and_the_line_is_still_known(): void
    {
        $file = $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA DE ANA']]));
        $this->importFile($this->bank->id, $file);
        TreasuryStatementLineModel::query()->update(['text' => null]);

        $this->assertRefused(StatementRefusal::NothingNew, fn () => $this->importFile($this->bank->id, $file));
        $this->assertStringNotContainsString('ANA', json_encode(DB::table('treasury_statement_lines')->get(), JSON_THROW_ON_ERROR));
    }

    public function test_only_the_days_of_years_that_take_entries_are_imported(): void
    {
        $this->travelTo('2027-02-10 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved($this->year);
        $rows = [['30/12/2025', 'Antes', '1,00', '101,00'], ['30/12/2026', 'Aprobado', '1,00', '102,00'], ['01/01/2027', 'Abierto', '1,00', '103,00'], ['11/02/2027', 'Mañana', '1,00', '104,00']];

        $done = $this->importFile($this->bank->id, $this->csv($rows), $this->columns());

        $this->assertSame([1, 1, 1, 1, 0], [$done->beforeStart, $done->approved, $done->later, $done->new, $done->blocked]);
        $this->assertSame(['2027-01-01 100 Abierto'], $this->linesOf($this->bank->id));
        $this->assertSame(10_400, $done->closing?->cents);
    }

    public function test_those_of_a_closed_year_wait_for_it(): void
    {
        $this->closed($this->year);

        $done = $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));

        $this->assertSame([1, 1], [$done->new, $done->blocked]);
    }

    public function test_a_day_with_no_year_open_yet_waits_too(): void
    {
        $this->travelTo('2027-02-10 10:00:00');

        $this->assertSame([1, 0], [($done = $this->importFile($this->bank->id, $this->csv([['02/01/2027', 'Cuota', '30,00', '130,00']]), $this->columns()))->new, $done->blocked]);
    }

    public function test_a_gap_since_the_last_statement_is_told(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));

        $done = $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260502', 100]], opening: 15_000, from: '260501', to: '260531')));

        $this->assertSame(2_000, $done->gap?->cents);
    }

    public function test_nothing_is_missing_after_a_statement_that_goes_on_past_the_day(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260402', 500], ['260502', 700]], opening: 13_000, from: '260401', to: '260531')));

        $done = $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260502', 700], ['260602', 900]], opening: 13_500, from: '260501', to: '260610')));

        $this->assertNotInstanceOf(Money::class, $done->gap);
    }

    public function test_the_columns_are_chosen_once(): void
    {
        $rows = [['02/03/2026', 'Cuota', '30,00', '130,00']];
        $outline = $this->imports()->outline(new StatementFileDTO($this->bank->id, $this->fileWith($this->csv($rows))));
        $this->assertSame([false, 2, $this->columns()->toArray()], [$outline->areRemembered, $outline->headerRow, $outline->columns?->toArray()]);
        $this->assertSame([1 => ['Titular', 'Asociación de ejemplo'], 2 => ['Fecha', 'Concepto', 'Importe', 'Saldo']], $outline->headers);
        $this->assertRefused(StatementRefusal::ColumnsNeeded, fn () => $this->importFile($this->bank->id, $this->csv($rows)));

        $this->importFile($this->bank->id, $this->csv($rows), $this->columns());
        $next = $this->csv([['04/04/2026', '130,00', 'Luz', '-5,00']], ['Fecha', 'Saldo', 'Concepto', 'Importe']);

        $this->assertTrue($this->imports()->outline(new StatementFileDTO($this->bank->id, $this->fileWith($next)))->areRemembered);
        $this->importFile($this->bank->id, $next);
        $this->assertSame('2026-04-04 -500 Luz', $this->linesOf($this->bank->id)[1]);

        $changed = $this->csv([['04/05/2026', 'Agua', '-6,00', '10,00']], ['Fecha', 'Concepto', 'Cantidad', 'Saldo']);
        $this->assertFalse($this->imports()->outline(new StatementFileDTO($this->bank->id, $this->fileWith($changed)))->areRemembered);
        $this->assertRefused(StatementRefusal::ColumnsNeeded, fn () => $this->importFile($this->bank->id, $changed));
    }

    public function test_one_of_another_account_of_the_treasury_is_refused(): void
    {
        $savings = $this->anAccount('Ahorro', iban: self::OTHER_IBAN);

        $refused = $this->assertRefused(StatementRefusal::OtherAccount, fn () => $this->importFile($savings->id, $this->norma43($this->norma43Account([['260302', 1]]))));
        $this->assertSame('Banco', $refused->name);
        $this->assertRefused(StatementRefusal::OtherAccount, fn () => $this->importFile($savings->id, $this->csv([['02/03/2026', 'x', '1,00', '1,00']], above: 'Cuenta;ES91 2100 0418 4502 0005 1332'), $this->columns()));
        // The one a transfer names is not the one of the statement
        $this->assertSame(1, $this->importFile($savings->id, $this->csv([['02/03/2026', 'A ES91 2100 0418 4502 0005 1332', '1,00', '1,00']]), $this->columns())->new);
    }

    public function test_one_of_an_unknown_account_needs_somebody_to_say_which(): void
    {
        $other = $this->anAccount('Sin IBAN');
        $contents = $this->norma43($this->norma43Account([['260302', 100]]), $this->norma43Account([['260303', 200]], but: ['account' => '999900010000007777']));

        $this->assertSame(['7777'], $this->imports()->outline(new StatementFileDTO($other->id, $this->fileWith($contents)))->fileAccounts, 'Never the one of another account');
        $this->assertSame([], $this->imports()->outline(new StatementFileDTO($this->bank->id, $this->fileWith($contents)))->fileAccounts);
        $this->assertRefused(StatementRefusal::UnknownAccount, fn () => $this->importFile($other->id, $contents));
        $this->importFile($other->id, $contents, fileAccount: 0);
        $this->assertSame(['2026-03-03 200 MOVIMIENTO'], $this->linesOf($other->id));
    }

    public function test_a_sheet_with_an_unknown_iban_needs_somebody_to_say_so_too(): void
    {
        $contents = $this->csv([['02/03/2026', 'Cuota', '30,00', '130,00']], above: 'Cuenta;'.self::OTHER_IBAN);

        $this->assertSame(['6789'], $this->imports()->outline(new StatementFileDTO($this->bank->id, $this->fileWith($contents)))->fileAccounts);
        $this->assertRefused(StatementRefusal::UnknownAccount, fn () => $this->importFile($this->bank->id, $contents, $this->columns()));
        $this->assertRefused(StatementRefusal::UnknownAccount, fn () => $this->importFile($this->bank->id, $contents, $this->columns(), fileAccount: 3));
        $this->assertSame(1, $this->importFile($this->bank->id, $contents, $this->columns(), fileAccount: 0)->new);

        // With its own beside it there is nothing to ask
        $own = $this->csv([['03/03/2026', 'Cuota', '30,00', '160,00']], above: self::IBAN.';'.self::OTHER_IBAN);
        $this->assertSame([], $this->imports()->outline(new StatementFileDTO($this->bank->id, $this->fileWith($own)))->fileAccounts);
        $this->assertSame(1, $this->importFile($this->bank->id, $own, $this->columns())->new);
    }

    public function test_only_a_bank_account_in_use_takes_statements(): void
    {
        $unclassified = $this->anAccount('Por clasificar');
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $unclassified->id));

        $this->assertSame(StatementRefusal::NotABank, $this->imports()->refusal($this->anAccount('Caja', AccountType::Cash)->id));
        $this->assertSame(StatementRefusal::NotARealAccount, $this->imports()->refusal($unclassified->id));
        $this->assertSame(StatementRefusal::AccountOff, $this->imports()->refusal($this->anAccount('Vieja', isActive: false)->id));
        $this->assertNotInstanceOf(StatementRefusal::class, $this->imports()->refusal($this->bank->id));
    }

    public function test_a_file_that_cannot_be_read_imports_nothing(): void
    {
        try {
            $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]], but: ['closing' => 1])));
            $this->fail('Imported');
        } catch (StatementUnreadableException $exception) {
            $this->assertSame(StatementProblem::Totals, $exception->problem);
        }

        try {
            $this->importFile($this->bank->id, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".'an old .xls');
            $this->fail('Imported');
        } catch (SpreadsheetReadException $exception) {
            $this->assertSame(SpreadsheetReadFailure::UnsupportedType, $exception->reason);
        }

        $this->assertSame([], $this->linesOf($this->bank->id));
    }

    public function test_it_takes_up_to_its_limit_of_lines(): void
    {
        $moves = static fn (int $count): array => array_map(static fn (int $index): array => ['260302', 1, 'CUOTA '.$index], range(1, $count));

        $this->assertSame(StatementImportServiceInterface::MAX_LINES, $this->importFile($this->bank->id, $this->norma43($this->norma43Account($moves(StatementImportServiceInterface::MAX_LINES))))->new);

        $this->expectException(StatementUnreadableException::class);
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account($moves(StatementImportServiceInterface::MAX_LINES + 1))));
    }

    public function test_undoing_an_import_takes_all_of_it_away(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA'], ['260303', 1, 'OTRA']])));
        $import = TreasuryStatementImportModel::query()->sole()->id;
        // Another one that points to it
        $this->importFile($this->bank->id, $this->csv([['02/03/2026', 'Cuota nueva', '30,00', '130,00']]), $this->columns());

        $undoing = $this->imports()->undoing($import);
        $this->assertSame([2, 0], [$undoing->lines, $undoing->discarded]);
        $this->imports()->undo($import, $undoing->fingerprint, null);

        $this->assertSame(['2026-03-02 3000 Cuota nueva'], $this->linesOf($this->bank->id));
        $this->assertNull(TreasuryStatementLineModel::query()->sole()->repeats_line_id);
        $history = $this->history(ChangeSubject::Statement, $this->bank->id);
        $this->assertSame(['deleted', 'statement_lines: 2 → -'], [$history[2][0], $history[2][2][4]]);
        $this->expectException(StatementNotFoundException::class);
        $this->imports()->undoing($import);
    }

    public function test_an_import_changed_since_it_was_read_is_not_undone(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));
        $import = TreasuryStatementImportModel::query()->sole()->id;
        $read = $this->imports()->undoing($import)->fingerprint;
        app(StatementLineServiceInterface::class)->discard([TreasuryStatementLineModel::query()->sole()->id], DiscardReason::Repeated, null, null);

        $this->assertRefused(StatementRefusal::ChangedMeanwhile, fn () => $this->imports()->undo($import, $read, null));
        $this->assertCount(1, $this->linesOf($this->bank->id));
    }

    public function test_one_discarded_for_being_there_already_waits_again_when_the_other_goes(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA'], ['260303', 100, 'OTRA']])));
        $import = TreasuryStatementImportModel::query()->sole()->id;
        $this->importFile($this->bank->id, $this->csv([['02/03/2026', 'Cuota nueva', '30,00', '130,00'], ['03/03/2026', 'Otra nueva', '1,00', '131,00']]), $this->columns());
        $repeated = TreasuryStatementLineModel::query()->whereNotNull('repeats_line_id')->orderBy('position')->pluck('id')->all();
        $this->assertCount(2, $repeated);
        $read = $this->imports()->undoing($import)->fingerprint;
        $lines = app(StatementLineServiceInterface::class);
        $lines->discard([$repeated[0]], DiscardReason::Repeated, 'Es la misma', null);
        $lines->discard([$repeated[1]], DiscardReason::Cancelled, null, null);

        $this->assertRefused(StatementRefusal::ChangedMeanwhile, fn () => $this->imports()->undo($import, $read, null));
        $undoing = $this->imports()->undoing($import);
        $this->assertSame(1, $undoing->back);
        $this->imports()->undo($import, $undoing->fingerprint, null);

        $this->assertSame([null, 'cancelled'], TreasuryStatementLineModel::query()->orderBy('position')->pluck('discard_reason')->all());
        $this->assertNull(TreasuryStatementLineModel::query()->whereKey($repeated[0])->sole()->discard_note);
    }

    public function test_a_change_that_leaves_the_same_counts_is_told_too(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000], ['260303', 1]])));
        $import = TreasuryStatementImportModel::query()->sole()->id;
        [$one, $other] = array_values(TreasuryStatementLineModel::query()->orderBy('position')->pluck('id')->all());
        $lines = app(StatementLineServiceInterface::class);
        $lines->discard([$one], DiscardReason::Repeated, null, null);
        $read = $this->imports()->undoing($import)->fingerprint;
        $lines->recover([$one]);
        $lines->discard([$other], DiscardReason::Repeated, null, null);

        $this->assertRefused(StatementRefusal::ChangedMeanwhile, fn () => $this->imports()->undo($import, $read, null));
    }

    public function test_an_import_with_lines_of_an_approved_year_stays(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));
        $import = TreasuryStatementImportModel::query()->sole()->id;
        $this->travelTo('2027-02-01 10:00:00');
        $this->closed($this->year);
        // Closed, it may still be reopened and imported again
        $this->assertSame(1, $this->imports()->undoing($import)->lines);
        app(FiscalYearServiceInterface::class)->approve($this->year->id);

        $this->assertRefused(StatementRefusal::ApprovedYear, fn () => $this->imports()->undo($import, $this->imports()->undoing($import)->fingerprint, null));
        $this->assertCount(1, $this->linesOf($this->bank->id));
    }

    public function test_what_the_bank_wrote_never_goes_in_a_fault_of_the_database(): void
    {
        $day = new DateTimeImmutable('2026-03-02');
        $import = new StatementImport(Str::uuid7()->toString(), $this->bank->id, StatementFormat::Csv, $day, $day, null, null, null);
        $line = ['move' => new StatementMove(1, $day, null, Money::fromCents(100), 'A ANA PEREZ', null), 'textKey' => 'x', 'repeatsId' => Str::uuid7()->toString()];

        try {
            app(StatementRepositoryInterface::class)->add($import, [$line]);
        } catch (Throwable $fault) {
            $this->assertSame(RuntimeException::class, $fault::class);
            $this->assertStringStartsWith('The lines of a bank statement cannot be stored: SQLSTATE 23', $fault->getMessage());
            $this->assertStringNotContainsString('ANA', $fault->getMessage());
            $this->assertNotInstanceOf(Throwable::class, $fault->getPrevious());

            return;
        }

        $this->fail('A line cannot repeat one that is not there');
    }

    public function test_the_days_and_the_lines_ask_for_little(): void
    {
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });
        $asked = function (callable $do) use (&$queries): int {
            $before = $queries;
            $do();

            return $queries - $before;
        };
        $file = fn (int $days): StatementFileDTO => new StatementFileDTO($this->bank->id, $this->fileWith($this->norma43($this->norma43Account(array_map(static fn (int $n): array => [sprintf('2603%02d', $n), $n], range(1, $days))))));
        [$few, $many] = [$file(1), $file(25)];

        $this->assertSame($asked(fn () => $this->imports()->preview($few)), $asked(fn () => $this->imports()->preview($many)));
        $this->imports()->import($many, null);
        $ids = array_values(TreasuryStatementLineModel::query()->pluck('id')->all());
        $this->assertLessThan(40, $asked(fn () => app(StatementLineServiceInterface::class)->discard($ids, DiscardReason::Repeated, null, null)));
    }

    public function test_an_account_with_statements_is_not_deleted(): void
    {
        $account = $this->anAccount('Nueva', iban: self::OTHER_IBAN);
        $this->importFile($account->id, $this->csv([['02/03/2026', 'x', '1,00', '1,00']]), $this->columns());

        $this->assertSame(AccountRefusal::HasStatements, app(AccountServiceInterface::class)->deletionRefusal($account->id));
    }

    public function test_lines_are_discarded_saying_why_and_come_back(): void
    {
        $user = UserModel::factory()->create();
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000], ['260303', 1]])));
        $ids = array_values(TreasuryStatementLineModel::query()->orderBy('position')->pluck('id')->all());
        $lines = app(StatementLineServiceInterface::class);

        $this->assertSame(1, $lines->discard([$ids[0]], DiscardReason::Other, ' Lo devolvió ', $user->id));
        $this->assertSame(1, $lines->discard($ids, DiscardReason::Repeated, null, null), 'One discarded already stays as it was');
        $line = TreasuryStatementLineModel::query()->whereKey($ids[0])->sole();
        $this->assertSame(['other', 'Lo devolvió', $user->id, '2026-06-15 10:00:00'], [$line->discard_reason, $line->discard_note, $line->discarded_by, $line->discarded_at?->format('Y-m-d H:i:s')]);

        $this->assertSame(2, $lines->recover($ids));
        $this->assertSame([null, null, null, null], array_values($line->refresh()->only(['discard_reason', 'discard_note', 'discarded_by', 'discarded_at'])));

        $this->expectException(\InvalidArgumentException::class);
        $lines->discard($ids, DiscardReason::Other, ' ', null);
    }

    private function imports(): StatementImportServiceInterface
    {
        return app(StatementImportServiceInterface::class);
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

        $this->fail('Expected '.$reason->value);
    }
}
