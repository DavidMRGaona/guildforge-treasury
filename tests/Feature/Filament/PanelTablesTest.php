<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Filament\Actions\RowDetailsAction;
use Filament\Actions\ActionGroup;
use Filament\Tables\Columns\Column;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Livewire;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ListFiscalYears;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ListTreasuryAccounts;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ListTreasuryActivities;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ListTreasuryBudgets;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\ListTreasuryCategories;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ManagePayments;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ListTreasuryGrants;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ListTreasuryPendings;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ManageStatementImports;
use Modules\Treasury\Filament\Support\ActivityActions;
use Modules\Treasury\Filament\Support\BalanceCheckActions;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\PaymentActions;
use Modules\Treasury\Filament\Support\PendingActions;
use Modules\Treasury\Filament\Support\StatementLineActions;
use Modules\Treasury\Filament\Support\StatementMatchActions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Filament\AssertsGlobalSearchConvention;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The tables fit the panel at 375, 768, 1024 and 1280 px with the sidebar open (core#383): row
 * actions in one ⋯ menu headed by «Ver detalles», and the secondary columns only from the width
 * where they fit. The panel search finds every resource.
 */
final class PanelTablesTest extends ModuleTestCase
{
    use AssertsGlobalSearchConvention;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryBudgetResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, TreasuryStatementLineResource::class, FiscalYearResource::class, TreasuryAccountResource::class, TreasuryCategoryResource::class]);
        $this->actingAsPanelAdmin();
    }

    /**
     * @return array<string, array{class-string<HasTable>, array<string, string|null>, list<string>}>
     */
    public static function tables(): array
    {
        return [
            'ledger' => [
                ListTreasuryEntries::class,
                ['occurred_on' => 'sm', 'concept' => null, 'category' => 'md', 'account' => 'xl', 'activity' => '2xl', 'amount' => null],
                ['view', 'edit', EntryActions::VOUCHERS, EntryActions::REVERSE, PaymentActions::KEEP, PaymentActions::ANNUL, ChangeHistory::ENTRY, 'delete'],
            ],
            'payments not entered' => [
                ManagePayments::class,
                ['paid_on' => 'sm', 'concept' => null, 'waits_for' => 'md', 'source' => '2xl', 'amount' => null],
                [PaymentActions::VOUCHERS, PaymentActions::ANNUL, PaymentActions::DELETE_VOUCHERS],
            ],
            'activities' => [
                ListTreasuryActivities::class,
                ['name' => null, 'days' => 'sm', 'budget' => 'md', 'income' => 'xl', 'expenses' => 'xl', 'result' => null],
                ['view', 'edit', ActivityActions::ARCHIVE, ActivityActions::RECOVER, ChangeHistory::ACTIVITY, 'delete'],
            ],
            'grants' => [
                ListTreasuryGrants::class,
                ['reference' => null, 'status' => 'sm', 'activity' => '2xl', 'justify_by' => 'md', 'received' => 'xl', 'left' => 'xl', 'granted' => null],
                ['view', 'edit', ChangeHistory::GRANT, 'delete'],
            ],
            'pendings' => [
                ListTreasuryPendings::class,
                ['concept' => null, 'direction' => 'sm', 'year' => 'md', 'category' => 'xl', 'amount' => 'xl', 'left' => null],
                ['view', 'edit', PendingActions::SETTLE, PendingActions::WRITE_OFF, PendingActions::UNDO_WRITE_OFF, ChangeHistory::PENDING, 'delete'],
            ],
            'statement lines' => [
                ListStatementLines::class,
                ['occurred_on' => 'sm', 'text' => null, 'account' => 'xl', 'value_on' => '2xl', 'balance' => '2xl', 'amount' => null],
                [StatementMatchActions::MATCH, StatementMatchActions::ENTER, StatementMatchActions::UNDO, StatementLineActions::DISCARD, StatementLineActions::RECOVER],
            ],
            'statements imported' => [
                ManageStatementImports::class,
                ['period' => null, 'account' => 'md', 'lines_count' => null, 'closing' => 'sm', 'created_at' => 'xl', 'imported_by' => '2xl', 'format' => '2xl'],
                ['delete'],
            ],
            'budgets' => [
                ListTreasuryBudgets::class,
                ['label' => null, 'budget' => null, 'assembly_on' => 'sm', 'planned' => 'md', 'version' => 'xl'],
                ['view'],
            ],
            'fiscal years' => [
                ListFiscalYears::class,
                ['label' => null, 'status' => null, 'period' => 'sm', 'opened_by' => 'xl'],
                ['view', 'closing', 'edit', 'delete'],
            ],
            'accounts' => [
                ListTreasuryAccounts::class,
                ['name' => null, 'type' => null, 'balance' => null, 'iban' => 'xl', 'is_active' => 'sm', 'squared_on' => 'md', 'updated_at' => '2xl'],
                [BalanceCheckActions::CHECK, BalanceCheckActions::LIST, 'edit', 'delete'],
            ],
            'categories' => [
                ListTreasuryCategories::class,
                ['name' => null, 'type' => null, 'line' => 'md', 'left' => 'xl', 'is_active' => 'sm', 'is_prize' => 'xl'],
                ['edit', 'delete'],
            ],
        ];
    }

    /**
     * @param  class-string<HasTable>  $page
     * @param  array<string, string|null>  $columns
     * @param  list<string>  $actions
     */
    #[DataProvider('tables')]
    public function test_it_fits(string $page, array $columns, array $actions): void
    {
        $component = Livewire::test($page)->instance();
        $this->assertInstanceOf(HasTable::class, $component);
        $table = $component->getTable();

        $this->assertSame($columns, $this->breakpoints($table));
        $this->assertCount(1, $table->getRecordActions());
        $group = $table->getRecordActions()[0];
        $this->assertInstanceOf(ActionGroup::class, $group);
        $this->assertSame([RowDetailsAction::NAME, ...$actions], array_keys($group->getFlatActions()));
    }

    public function test_every_resource_says_how_the_panel_search_finds_it(): void
    {
        $this->assertPanelResourcesDeclareGlobalSearch('Modules\\Treasury\\');
    }

    /**
     * @return array<string, string|null>
     */
    private function breakpoints(Table $table): array
    {
        return array_map(static fn (Column $column): ?string => $column->getVisibleFrom(), $table->getColumns());
    }
}
