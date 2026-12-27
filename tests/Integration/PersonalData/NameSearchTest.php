<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\PersonalData;

use App\Domain\Payments\PaymentNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Names\StoredTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

final class NameSearchTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use ImportsStatements;

    /** Columns with letters that hold nothing anybody wrote: ids, stored values, addresses of files */
    private const array NOT_TEXTS = [
        'treasury_accounts.type', 'treasury_activities.link_type', 'treasury_activities.link_id',
        'treasury_balance_checks.checked_by', 'treasury_budgets.status', 'treasury_budgets.decided_by',
        'treasury_categories.type', 'treasury_categories.equity_kind', 'treasury_categories.model_line', 'treasury_categories.reserved',
        'treasury_changes.subject_type', 'treasury_changes.action', 'treasury_changes.actor_id',
        'treasury_annual_accounts.closed_by', 'treasury_annual_accounts.approved_by',
        'treasury_entries.kind', 'treasury_entries.movement', 'treasury_entries.created_by',
        'treasury_fiscal_years.label', 'treasury_fiscal_years.status', 'treasury_fiscal_years.opened_by',
        'treasury_grants.status', 'treasury_grant_shares.kind', 'treasury_locks.name',
        'treasury_payments.source_type', 'treasury_payments.state', 'treasury_payments.waits_for', 'treasury_payments.method',
        'treasury_payment_notices.source_type', 'treasury_payment_notices.notice',
        'treasury_payment_sources.type', 'treasury_payment_sources.label', 'treasury_payment_sources.activated_by',
        'treasury_payment_sources.pass_outcome', 'treasury_payment_sources.rejected_ids',
        'treasury_pendings.origin', 'treasury_pendings.direction',
        // The titles of the columns of a bank's sheet
        'treasury_statement_layouts.columns',
        'treasury_statement_imports.format', 'treasury_statement_imports.imported_by',
        'treasury_statement_lines.text_key', 'treasury_statement_lines.discard_reason', 'treasury_statement_lines.discarded_by',
        'treasury_statement_matches.matched_by',
        // Ids of vouchers, and a random name
        'treasury_voucher_archives.status', 'treasury_voucher_archives.file', 'treasury_voucher_archives.fingerprint', 'treasury_voucher_archives.unreadable',
        'treasury_vouchers.file_path', 'treasury_vouchers.file_kind',
        'treasury_write_offs.created_by',
    ];

    /** What points to something, or says which record it is */
    private const array IDS = [
        'id', 'account_id', 'activity_id', 'actor_id', 'budget_id', 'category_id', 'entry_id', 'fiscal_year_id', 'grant_id', 'import_id',
        'left_entry_id', 'line_id', 'link_id', 'payment_id', 'pending_id', 'repeats_line_id', 'reverses_entry_id', 'settled_pending_id',
        'settles_pending_id', 'source_id', 'subject_id', 'to_account_id',
    ];

    /** What the copy of a closed year holds that nobody wrote: ids, stored values, days and years */
    private const array NOT_TEXTS_OF_FIGURES = ['account_id', 'activity_id', 'assembly_on', 'category_id', 'detail', 'ends_on', 'grant_id', 'granted_on', 'id', 'label', 'line', 'section', 'starts_on', 'status', 'type'];

    /** Fields of the history that hold figures, dates, ids and stored values */
    private const array NOT_TEXTS_OF_HISTORY = [
        'surplus', 'net_worth', 'inventory_value', 'balance', 'equity_kind', 'equity_amount', 'pending_direction', 'pending_amount',
        'kind', 'occurred_on', 'amount', 'starts_on', 'ends_on', 'link', 'budget_version', 'budget_amount', 'assembly_on', 'movement',
        'source_amount', 'source_paid_on', 'source_method', 'reverses_occurred_on', 'settled_amount', 'pending_kind', 'fiscal_year',
        'grant_status', 'requested_amount', 'granted_amount', 'received_before', 'spent_before', 'granted_on', 'runs_from', 'runs_until', 'justify_by',
        'grant_received', 'grant_spent', 'grant_repaid', 'vouchers_waiting', 'voucher_file', 'voucher_issued_on', 'forgotten',
        'checked_on', 'real_balance', 'book_balance', 'checked_by', 'checked_at',
        'statement_from', 'statement_to', 'statement_on', 'statement_format', 'statement_lines', 'statement_closing',
    ];

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();
        parent::tearDown();
    }

    public function test_every_column_with_a_text_is_looked_into_or_said_not_to_hold_any(): void
    {
        $looked = array_map(static fn (TextPlace $place): string => StoredTexts::table($place).'.'.StoredTexts::column($place), TextPlace::cases());
        $unknown = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (! str_starts_with($table, 'treasury_')) {
                continue;
            }

            foreach (Schema::getColumns($table) as $column) {
                $name = $table.'.'.$column['name'];
                $isOther = in_array($column['name'], self::IDS, true) || preg_match('/int|bool|date|time|numeric/', $column['type_name']) === 1;

                if (! $isOther && ! in_array($name, [...$looked, ...self::NOT_TEXTS], true)) {
                    $unknown[] = $name;
                }
            }
        }

        $this->assertSame([], $unknown, 'Add each column to TextPlace, or here if nobody writes in it.');
    }

    public function test_every_field_of_the_history_is_looked_into_or_said_not_to_hold_any(): void
    {
        $fields = __('treasury::messages.history.fields', locale: 'es');
        $this->assertIsArray($fields);

        $this->assertEqualsCanonicalizing(array_keys($fields), [...StoredTexts::FIELDS_OF_HISTORY, ...self::NOT_TEXTS_OF_HISTORY]);
    }

    public function test_every_text_of_the_copy_of_a_closed_year_is_looked_into_or_said_not_to_be_one(): void
    {
        $this->aLoan();
        $this->approveBudget($this->year);
        $grant = $this->aGrant();
        $this->anEntry(cents: 4_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 3_000)]);
        $this->aPending($this->year);
        $this->approved($this->year);
        $keys = [];
        $figures = json_decode((string) DB::table('treasury_annual_accounts')->value('figures'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($figures);
        array_walk_recursive($figures, static function (mixed $value, int|string $key) use (&$keys): void {
            if (is_string($value)) {
                $keys[$key] = $key;
            }
        });

        $this->assertEqualsCanonicalizing([...StoredTexts::NAMES_OF_FIGURES, ...self::NOT_TEXTS_OF_FIGURES], array_values($keys));
    }

    public function test_it_finds_a_name_in_every_plain_column(): void
    {
        $this->aLoan();
        $this->closed($this->year);
        // Written by the bank and by another module, which this says nothing of
        $elsewhere = [TextPlace::StatementText, TextPlace::StatementNote, TextPlace::PaymentConcept];

        foreach (TextPlace::cases() as $place) {
            if ($place === TextPlace::AnnualFigures || $place === TextPlace::History || in_array($place, $elsewhere, true)) {
                continue;
            }

            DB::table(StoredTexts::table($place))->limit(1)->update([StoredTexts::column($place) => 'De Zoila Núñez']);
            $this->assertContains($place, $this->placesOf('zoila nunez'), $place->value);
        }
    }

    public function test_it_finds_it_in_the_history_of_what_is_there_no_more(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(concept: 'Devuelto a Ana García');
        $this->editEntry($entry->id, $this->entryData(concept: 'Devuelto'));
        $this->assertSame([TextPlace::History], $this->placesOf('Ana García'));

        $this->deleteEntry($entry->id);
        $this->assertSame([TextPlace::History], $this->placesOf('Ana García'));
    }

    public function test_it_says_where_it_is_inside_the_history(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(concept: 'Devuelto a Ana García');
        $this->editEntry($entry->id, $this->entryData(cents: 2_000, concept: 'Devuelto'));

        $match = $this->find('Ana García')[0];

        $this->assertSame('Devuelto a Ana García', $match->text);
        $this->assertSame([1, 'from'], $match->path);
    }

    public function test_it_finds_it_in_the_copies_of_the_closed_years(): void
    {
        $this->aLoan();
        $this->aPending($this->year, PendingDirection::Payable, concept: 'Comida de Ana García');
        $this->approved($this->year);

        $matches = array_values(array_filter($this->find('Ana García'), static fn (NameMatchDTO $match): bool => $match->place === TextPlace::AnnualFigures));

        $this->assertEqualsCanonicalizing(['Préstamo de Ana García', 'Comida de Ana García'], array_map(static fn (NameMatchDTO $match): string => $match->text, $matches));
    }

    public function test_it_finds_it_in_what_the_bank_writes_and_in_why_a_line_was_discarded(): void
    {
        $bank = $this->anAccount();
        $this->firstYear('2026-01-01', $this->opening([$bank->id => 100_000]));
        $this->importFile($bank->id, $this->csv([['02/03/2026', 'BIZUM DE ANA GARCIA', '30,00', '1.030,00'], ['03/03/2026', 'COMISION', '-1,00', '1.029,00']]), $this->columns());
        $line = TreasuryStatementLineModel::query()->where('amount_cents', -100)->sole();
        app(StatementLineServiceInterface::class)->discard([$line->id], DiscardReason::Other, 'La puso Ana García', null);

        $this->assertSame([TextPlace::StatementText, TextPlace::StatementNote], $this->placesOf('Ana García'));
    }

    public function test_it_finds_it_in_a_voucher_that_waits_with_its_payment(): void
    {
        InMemoryPaymentSource::install($this->app);
        $year = $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accountsForPayments(), 0)));
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        app(VoucherServiceInterface::class)->save($this->theEntry()->id, new VoucherList([new Voucher(null, 'https://example.org/recibo', issuerTaxId: '12.345.678-Z')]), new VoucherList()->fingerprint(), null);
        app(FiscalYearServiceInterface::class)->delete($year->id, null);
        $this->assertDatabaseHas('treasury_vouchers', ['entry_id' => null]);

        $this->assertContains(TextPlace::VoucherIssuerTaxId, $this->placesOf('12345678Z'));
    }

    public function test_figures_dates_and_stored_values_are_not_looked_into(): void
    {
        $this->aLoan();
        $this->approved($this->year);

        // The kind of an entry, the section of a balance sheet and a day
        foreach (['equity', 'treasury', '2026-03-01'] as $value) {
            $this->assertSame([], $this->placesOf($value), $value);
        }
    }

    /** Nobody knows whether it says the name, so it is never taken for one that does not */
    public function test_a_text_that_cannot_be_read_is_told_and_leaves_the_others_to_be_found(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Regalo a Ana García');
        $name = SearchedName::fromString('Ana García');
        $limits = [ini_set('pcre.backtrack_limit', '1'), ini_set('pcre.jit', '0')];

        try {
            $found = app(NameSearchInterface::class)->find([$name]);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limits[0]);
            ini_set('pcre.jit', (string) $limits[1]);
        }

        $concept = array_find($found, static fn (NameMatchDTO $match): bool => $match->place === TextPlace::EntryConcept);
        $this->assertTrue($concept?->isUnreadable);
        $this->assertFalse($this->find('Ana García')[0]->isUnreadable);
    }

    public function test_without_a_name_there_is_nothing_to_find(): void
    {
        $this->aLoan();
        $this->assertSame([], app(NameSearchInterface::class)->find([]));
    }

    public function test_a_text_that_says_two_of_the_names_is_told_once(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Ana García, ana@example.org');

        $this->assertCount(1, app(NameSearchInterface::class)->find([SearchedName::fromString('Ana García'), SearchedName::fromString('ana@example.org')]));
    }

    /**
     * A year with something in most of the tables, and money lent by somebody
     */
    private function aLoan(): void
    {
        $bank = $this->anAccount();
        $this->year = $this->firstYear('2026-01-01', $this->opening([$bank->id => 100_000], pendings: [$this->pending(PendingDirection::Receivable, 'Entradas sin cobrar', 2_000)]));
        $this->anActivity();
        $this->aDraft(BudgetOwner::fiscalYear($this->year->id));
        $loan = $this->anEquityCategory('Préstamo de Ana García', EquityKind::Loan);
        $this->anEntry(EntryKind::Equity, 5_000, categoryId: $loan->id, movement: EquityMovement::LoanReceived, concept: 'Entra el préstamo');
        $this->anEntry(vouchers: [new Voucher(null, 'https://example.org/recibo')]);
        $this->aGrant();
        $this->aCheck($bank, 105_000);
        $this->writeOff(TreasuryPendingModel::query()->sole()->id, $this->year);
    }

    /**
     * @return list<NameMatchDTO>
     */
    private function find(string $name): array
    {
        return app(NameSearchInterface::class)->find([SearchedName::fromString($name)]);
    }

    /**
     * @return list<TextPlace>
     */
    private function placesOf(string $name): array
    {
        return array_values(array_unique(array_map(static fn (NameMatchDTO $match): TextPlace => $match->place, $this->find($name)), SORT_REGULAR));
    }
}
