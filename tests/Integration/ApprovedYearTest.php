<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentNotice;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\DTOs\VoucherDraftDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Application\Services\VoucherFilesInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Throwable;

/**
 * Once the general assembly approves a year nothing of it changes, whoever asks and however. What may
 * still be done around it leaves its accounts as they were.
 */
final class ApprovedYearTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use ImportsStatements;
    use StoresVoucherFiles;

    /** Everything a year is made of */
    private const array TABLES = [
        'treasury_fiscal_years', 'treasury_annual_accounts', 'treasury_entries', 'treasury_grant_shares', 'treasury_pendings', 'treasury_write_offs',
        'treasury_budgets', 'treasury_budget_lines', 'treasury_opening_balances', 'treasury_opening_equity', 'treasury_balance_checks',
    ];

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private FiscalYear $year;

    private FiscalYear $next;

    private Entry $entry;

    private Grant $grant;

    private PendingItem $pending;

    private WriteOff $writeOff;

    private BalanceCheck $check;

    /** Two lines of the bank, the first one in the ledger */
    private string $entered;

    private string $waiting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-01 10:00:00');
        $this->bank = $this->anAccount();
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [$this->pending(PendingDirection::Receivable, 'Rifa', 5_000)]));
        $this->grant = $this->aGrant();
        $this->entry = $this->anEntry(cents: 4_000, activityId: $this->grant->activityId, grants: [$this->share($this->grant, GrantShareKind::Spent, 3_000)]);
        $this->pending = $this->aPending($this->year);
        $this->writeOff = $this->writeOff((string) TreasuryPendingModel::query()->where('concept', 'Rifa')->value('id'), $this->year);
        $this->check = $this->aCheck($this->bank, 96_000, '2026-12-31');
        $this->aDraft(BudgetOwner::fiscalYear($this->year->id));
        $this->approveBudget($this->year);
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260305', -500, 'UNO'], ['260306', -700, 'DOS']])), fileAccount: 0);
        [$this->entered, $this->waiting] = array_values(TreasuryStatementLineModel::query()->orderBy('position')->pluck('id')->all());
        app(StatementMatchServiceInterface::class)->enter($this->entered, $this->fromTheBank(), null);
        $this->next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved($this->year);
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    /**
     * @param  Closure(self): mixed  $change
     */
    #[DataProvider('changes')]
    public function test_nothing_of_it_changes(Closure $change): void
    {
        $before = $this->stored();
        $refused = null;

        try {
            $change($this);
        } catch (Throwable $exception) {
            $refused = $exception;
        }

        $this->assertStringEndsWith('RefusedException', $refused instanceof Throwable ? $refused::class : 'nothing refused it');
        $this->assertSame($before, $this->stored());
    }

    /**
     * @return array<string, array{Closure(self): mixed}>
     */
    public static function changes(): array
    {
        return [
            'an entry added' => [static fn (self $t) => $t->anEntry()],
            'an entry changed' => [static fn (self $t) => $t->editEntry($t->entry->id, $t->entryData(cents: 5_000))],
            'an entry taken to another year' => [static fn (self $t) => $t->editEntry($t->entry->id, $t->entryData(cents: 4_000, on: '2027-02-01'))],
            'an entry deleted' => [static fn (self $t) => $t->deleteEntry($t->entry->id)],
            'an entry shared to a grant' => [static fn (self $t) => self::in(EntryServiceInterface::class)->spendOnGrant($t->grant->id, [$t->entry->id => Money::fromCents(1_000)], null)],
            'an entry that settles something' => [static fn (self $t) => self::in(EntryServiceInterface::class)->settlePending($t->pending->id, [$t->entry->id => Money::fromCents(4_000)], null)],
            'a reversal in it' => [static fn (self $t) => $t->reverse($t->entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-12-31'), Money::fromCents(4_000), 'Contraasiento', 'Error'))],
            'something pending added' => [static fn (self $t) => $t->aPending($t->year, concept: 'Otra')],
            'something pending changed' => [static fn (self $t) => self::in(PendingServiceInterface::class)->update($t->pending->id, $t->pendingData(cents: 1_000), $t->pending->fingerprint(), null)],
            'something pending deleted' => [static fn (self $t) => self::in(PendingServiceInterface::class)->delete($t->pending->id, $t->pending->fingerprint(), null)],
            'something given up in it' => [static fn (self $t) => $t->writeOff($t->pending->id, $t->year, 'Otros ingresos')],
            'something given up undone' => [static fn (self $t) => self::in(PendingServiceInterface::class)->undoWriteOff($t->writeOff->id, null)],
            'a line of the bank entered' => [static fn (self $t) => self::in(StatementMatchServiceInterface::class)->enter($t->waiting, $t->fromTheBank(), null)],
            'a line of the bank matched' => [static fn (self $t) => self::in(StatementMatchServiceInterface::class)->match($t->waiting, [$t->entry->id], null)],
            'a line of the bank undone' => [static fn (self $t) => self::in(StatementMatchServiceInterface::class)->undo($t->entered, self::in(StatementMatchServiceInterface::class)->undoing($t->entered)->fingerprint, null)],
            'a statement undone' => [static function (self $t): void {
                $import = (string) TreasuryStatementImportModel::query()->value('id');
                self::in(StatementImportServiceInterface::class)->undo($import, self::in(StatementImportServiceInterface::class)->undoing($import)->fingerprint, null);
            }],
            'its opening' => [static fn (self $t) => $t->correct($t->opening([$t->bank->id => 1]))],
            'its budget' => [static fn (self $t) => self::in(BudgetServiceInterface::class)->startDraft(BudgetOwner::fiscalYear($t->year->id), BudgetSource::Blank, null)],
            'a balance check deleted' => [static fn (self $t) => self::in(BalanceCheckServiceInterface::class)->delete($t->check->id, null)],
            'its report' => [static fn (self $t) => self::in(ClosingServiceInterface::class)->saveReport($t->year->id, new AnnualReport('Otra'), (new AnnualReport)->fingerprint(), null)],
            'reopened' => [static fn (self $t) => $t->reopenYear($t->year->id)],
            'closed again' => [static fn (self $t) => $t->closeYear($t->year->id)],
            'approved again' => [static fn (self $t) => $t->approveYear($t->year->id, 'Otra acta')],
            'deleted' => [static fn (self $t) => self::in(FiscalYearServiceInterface::class)->delete($t->year->id, null)],
            'its account deleted' => [static fn (self $t) => self::in(AccountServiceInterface::class)->delete($t->bank->id)],
            'its category deleted' => [static fn (self $t) => self::in(CategoryServiceInterface::class)->delete($t->usual('Suministros'))],
            'its activity deleted' => [static fn (self $t) => self::in(ActivityServiceInterface::class)->delete($t->grant->activityId, null)],
            'its grant deleted' => [static fn (self $t) => self::in(GrantServiceInterface::class)->delete($t->grant->id, null)],
            'its grant taken to another activity' => [static fn (self $t) => $t->editGrant($t->grant->id, $t->grantData($t->anActivity('Otra')->id))],
        ];
    }

    public function test_what_goes_on_around_it_leaves_its_accounts_as_they_were(): void
    {
        $accounts = $this->shown();

        $this->reverse($this->entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-01-11'), Money::fromCents(4_000), 'Contraasiento', 'Error'));
        $this->editAccount($this->bank->id, new AccountDataDTO('Otro banco', AccountType::Bank));
        $this->editCategory($this->usual('Suministros'), new CategoryDataDTO('Luz y agua', CategoryType::Expense, ModelLine::Supplies, isActive: false));
        $this->editGrant($this->grant->id, $this->grantData($this->grant->activityId, GrantStatus::Closed, ['granted' => Money::fromCents(1_000)]));
        $this->aCheck($this->bank, 90_000, '2026-12-31');
        $this->anEntry(EntryKind::Expense, 9_000, '2027-01-10', settles: $this->pending->id);

        $this->assertSame($accounts, $this->shown());
        // What changed counts in the next one, which still balances
        $next = app(ClosingServiceInterface::class)->show($this->next->id)->accounts;
        $this->assertSame(0, $next->balance->gap()->cents);
        $this->assertSame(app(ClosingServiceInterface::class)->show($this->year->id)->accounts->balance->surplus->cents, $next->balance->earlierSurplus->cents);
        // The expense undone, and the grant it had earned
        $this->assertSame(4_000 - 3_000, $next->balance->surplus->cents);
    }

    public function test_an_automatic_payment_undone_at_its_source_is_undone_in_the_next_one(): void
    {
        $this->editAccount($this->bank->id, new AccountDataDTO('Banco de siempre', AccountType::Bank));
        $this->accountsForPayments();
        InMemoryPaymentSource::install($this->app);
        $this->followPayments();
        $this->paid(3_000, '2027-01-10');
        $this->announce(PaymentNotice::Recorded);
        $this->assertCount(1, $this->entered());
        $this->travelTo('2028-02-01 10:00:00');
        $this->approved($this->next);
        $third = app(FiscalYearServiceInterface::class)->openNext(null);
        $accounts = $this->shown($this->next);
        $entries = $this->entriesOf($this->next);

        // Of another amount, and then annulled
        $this->paid(2_000, '2027-01-10');
        $this->announce(PaymentNotice::Changed);
        $this->annulAtItsSource();

        $this->assertSame([$accounts, $entries], [$this->shown($this->next), $this->entriesOf($this->next)]);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->next->id, 'status' => 'approved', 'outdated_since' => null]);
        // Less what it had been: the 30 € it counted for in the approved one
        $balance = app(ClosingServiceInterface::class)->show($third->id)->accounts->balance;
        $this->assertSame([-3_000, 0], [$balance->surplus->cents, $balance->gap()->cents]);
    }

    public function test_a_line_of_the_bank_may_be_discarded_and_its_accounts_do_not_change(): void
    {
        $before = $this->stored();

        $this->assertSame(1, app(StatementLineServiceInterface::class)->discard([$this->waiting], DiscardReason::Repeated, null, null));

        $this->assertSame($before, $this->stored());
    }

    public function test_a_name_may_go_and_nothing_else_of_it_changes(): void
    {
        $before = $this->stored();
        $name = SearchedName::fromString('Rifa');

        $removed = app(NameRemovalInterface::class)->remove($name, array_map(static fn (NameMatchDTO $match): string => $match->key(), app(NameSearchInterface::class)->find([$name])), null);

        $this->assertGreaterThan(1, $removed->texts);
        $this->assertStringNotContainsString('Rifa', $this->stored());
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'approved', 'outdated_since' => null]);
        // The word itself, and the day the accounts say it
        $said = json_encode((string) DB::table('treasury_annual_accounts')->value('names_removed_at'));
        $this->assertSame(str_replace('Rifa', '[nombre retirado]', $before), str_replace('"names_removed_at":'.$said, '"names_removed_at":null', $this->stored()));
    }

    public function test_its_vouchers_may_change_and_its_accounts_do_not(): void
    {
        $before = $this->stored();
        $vouchers = app(VoucherServiceInterface::class);

        $vouchers->save($this->entry->id, new VoucherList([new Voucher(null, 'https://example.com/factura')]), (new VoucherList)->fingerprint(), null);

        $this->assertCount(1, $vouchers->of($this->entry->id)->vouchers);
        $this->assertSame($before, $this->stored());
    }

    public function test_the_files_of_its_vouchers_may_be_attached_and_taken_out(): void
    {
        $before = $this->stored();
        $vouchers = app(VoucherServiceInterface::class);

        app(VoucherFilesInterface::class)->storing([new VoucherDraftDTO(null, null, upload: $this->pdfFixture())], function (VoucherList $list) use ($vouchers): void {
            $vouchers->save($this->entry->id, $list, (new VoucherList)->fingerprint(), null);
        });

        $read = $vouchers->of($this->entry->id);
        $this->assertCount(1, $this->store()->files);
        $this->assertSame($before, $this->stored());

        $vouchers->save($this->entry->id, new VoucherList, $read->fingerprint(), null);
        $this->assertSame([], $this->store()->files);
        $this->assertSame($before, $this->stored());
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $service
     * @return T
     */
    private static function in(string $service): object
    {
        return app($service);
    }

    private function fromTheBank(): StatementEntryDTO
    {
        return new StatementEntryDTO(EntryKind::Expense, 'Del banco', $this->usual('Alquiler del local'));
    }

    private function shown(?FiscalYear $year = null): string
    {
        return app(ClosingServiceInterface::class)->show(($year ?? $this->year)->id)->accounts->toJson();
    }

    private function entriesOf(FiscalYear $year): string
    {
        return DB::table('treasury_entries')->where('fiscal_year_id', $year->id)->orderBy('id')->get()->toJson();
    }

    private function stored(): string
    {
        return (string) json_encode(array_map(static fn (string $table): array => DB::table($table)->orderBy(DB::getSchemaBuilder()->hasColumn($table, 'id') ? 'id' : 'fiscal_year_id')->get()->all(), array_combine(self::TABLES, self::TABLES)));
    }
}
