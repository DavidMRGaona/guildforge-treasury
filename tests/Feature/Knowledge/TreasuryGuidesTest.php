<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Knowledge;

use App\Application\Knowledge\Services\KnowledgeQueryServiceInterface;
use App\Domain\Knowledge\Enums\GuideAudience;
use App\Domain\Knowledge\ValueObjects\GuideId;
use App\Filament\Pages\KnowledgeBasePage;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Filament\Pages\RemoveNamePage;
use Modules\Treasury\Filament\Pages\TreasurySettingsPage;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\EditOpening;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ListFiscalYears;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\OpenFirstFiscalYear;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewFiscalYear;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\CreateTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\EditTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ListTreasuryAccounts;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ManageBalanceChecks;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\CreateTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\EditActivityBudgetDraft;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\EditTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ListTreasuryActivities;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ViewTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\EditTreasuryBudgetDraft;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ListTreasuryBudgets;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ViewTreasuryBudget;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\CreateTreasuryCategory;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\EditTreasuryCategory;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\ListTreasuryCategories;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ManagePayments;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\CreateTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\EditTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ListTreasuryGrants;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ViewTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\CreateTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\EditTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ListTreasuryPendings;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ViewTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ManageStatementImports;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Who sees each of the module's guides, and the help button on its panel pages
 */
final class TreasuryGuidesTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    private const array GUIDES = [
        'treasury.panel.budgets',
        'treasury.panel.closing',
        'treasury.panel.grants',
        'treasury.panel.ledger',
        'treasury.panel.payments',
        'treasury.panel.remove-name',
        'treasury.panel.statements',
        'treasury.panel.treasury',
    ];

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([
            TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryBudgetResource::class, TreasuryGrantResource::class,
            TreasuryPendingResource::class, TreasuryStatementLineResource::class, FiscalYearResource::class, TreasuryAccountResource::class, TreasuryCategoryResource::class,
        ], [TreasurySettingsPage::class, RemoveNamePage::class]);
        $this->artisanCommand('knowledge:sync')->assertSuccessful()->run();
    }

    public function test_an_admin_sees_every_guide_rendered_without_raw_markup(): void
    {
        $admin = UserModel::factory()->admin()->create();

        $this->assertSame(self::GUIDES, $this->visibleGuides($admin));
        foreach (self::GUIDES as $id) {
            $guide = $this->queries()->guide($admin, GuideAudience::Panel, GuideId::fromString($id));
            $this->assertNotNull($guide, $id);
            $this->assertSame('association', $guide->category->id);
            foreach (['[[', '{{', '[!'] as $raw) {
                $this->assertStringNotContainsString($raw, $guide->html, $id);
            }
        }
    }

    public function test_each_permission_shows_only_the_guides_for_what_it_allows(): void
    {
        $everybody = array_values(array_diff(self::GUIDES, ['treasury.panel.statements', 'treasury.panel.remove-name']));

        $this->assertSame($everybody, $this->visibleGuides($this->userWith(TreasuryPermissions::VIEW_ANY)));
        $this->assertSame($everybody, $this->visibleGuides($this->userWith(TreasuryPermissions::CLOSE)));
        // The bank's texts are only for whoever writes the ledger, and names are the administration's
        $this->assertSame(array_values(array_diff(self::GUIDES, ['treasury.panel.remove-name'])), $this->visibleGuides($this->userWith(TreasuryPermissions::MANAGE)));
        $this->assertSame([], $this->visibleGuides($this->userWith()));
    }

    public function test_only_whoever_writes_the_ledger_gets_the_buttons_to_pages_that_write_it(): void
    {
        $buttons = [
            'grants' => TreasuryGrantResource::getUrl('create', isAbsolute: false),
            'ledger' => TreasuryEntryResource::getUrl('create', isAbsolute: false),
            'payments' => TreasurySettingsPage::getUrl(isAbsolute: false),
            'treasury' => TreasurySettingsPage::getUrl(isAbsolute: false),
        ];
        $stays = [
            'grants' => TreasuryGrantResource::getUrl(isAbsolute: false),
            'ledger' => TreasuryEntryResource::getUrl(isAbsolute: false),
            'payments' => TreasuryEntryResource::getUrl('payments', isAbsolute: false),
            'treasury' => TreasuryEntryResource::getUrl(isAbsolute: false),
        ];
        $manages = $this->userWith(TreasuryPermissions::MANAGE);

        foreach ($buttons as $guide => $url) {
            $this->assertStringContainsString('href="'.$url.'"', $this->html($manages, $guide), $guide);
            foreach ([TreasuryPermissions::VIEW_ANY, TreasuryPermissions::CLOSE] as $permission) {
                $html = $this->html($this->userWith($permission), $guide);
                $this->assertStringNotContainsString('href="'.$url.'"', $html, $guide);
                // The condition takes away that one and no more
                $this->assertStringContainsString('href="'.$stays[$guide].'"', $html, $guide);
            }
        }
    }

    public function test_before_the_first_year_the_pages_open_their_guide(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->anAccount();

        $this->assertOpens([
            [ListFiscalYears::class, [], 'treasury'],
            [OpenFirstFiscalYear::class, [], 'treasury'],
        ]);
    }

    public function test_the_panel_pages_open_their_guide(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $year = $this->firstYear();
        $entry = $this->anEntry();
        $activity = $this->anActivity();
        $grant = $this->aGrant();
        $pending = $this->aPending($year);
        $account = TreasuryAccountResource::getModel()::query()->sole();
        $this->aDraft(BudgetOwner::fiscalYear($year->id));
        $this->aDraft(BudgetOwner::activity($activity->id));

        $this->assertOpens([
            [ViewFiscalYear::class, ['record' => $year->id], 'treasury'],
            [EditOpening::class, ['record' => $year->id], 'treasury'],
            [ListTreasuryAccounts::class, [], 'treasury'],
            [CreateTreasuryAccount::class, [], 'treasury'],
            [EditTreasuryAccount::class, ['record' => $account->getKey()], 'treasury'],
            [ListTreasuryCategories::class, [], 'treasury'],
            [CreateTreasuryCategory::class, [], 'treasury'],
            [EditTreasuryCategory::class, ['record' => $this->usual('Seguros')], 'treasury'],
            [TreasurySettingsPage::class, [], 'treasury'],
            [ListTreasuryEntries::class, [], 'ledger'],
            [CreateTreasuryEntry::class, [], 'ledger'],
            [EditTreasuryEntry::class, ['record' => $entry->id], 'ledger'],
            [ViewTreasuryEntry::class, ['record' => $entry->id], 'ledger'],
            [ManagePayments::class, [], 'payments'],
            [ListStatementLines::class, [], 'statements'],
            [ManageStatementImports::class, [], 'statements'],
            [ManageBalanceChecks::class, ['record' => $account->getKey()], 'statements'],
            [ListTreasuryBudgets::class, [], 'budgets'],
            [ViewTreasuryBudget::class, ['record' => $year->id], 'budgets'],
            [EditTreasuryBudgetDraft::class, ['record' => $year->id], 'budgets'],
            [ListTreasuryActivities::class, [], 'budgets'],
            [CreateTreasuryActivity::class, [], 'budgets'],
            [EditTreasuryActivity::class, ['record' => $activity->id], 'budgets'],
            [ViewTreasuryActivity::class, ['record' => $activity->id], 'budgets'],
            [EditActivityBudgetDraft::class, ['record' => $activity->id], 'budgets'],
            [ListTreasuryGrants::class, [], 'grants'],
            [CreateTreasuryGrant::class, [], 'grants'],
            [EditTreasuryGrant::class, ['record' => $grant->id], 'grants'],
            [ViewTreasuryGrant::class, ['record' => $grant->id], 'grants'],
            [ListTreasuryPendings::class, [], 'closing'],
            [CreateTreasuryPending::class, [], 'closing'],
            [EditTreasuryPending::class, ['record' => $pending->id], 'closing'],
            [ViewTreasuryPending::class, ['record' => $pending->id], 'closing'],
            [ViewClosing::class, ['record' => $year->id], 'closing'],
            [RemoveNamePage::class, [], 'remove-name'],
        ]);
    }

    public function test_whoever_only_looks_gets_the_general_guide_where_they_may_not_see_the_other(): void
    {
        $this->firstYear();
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        $this->assertOpens([[ManageBalanceChecks::class, ['record' => TreasuryAccountResource::getModel()::query()->sole()->getKey()], 'treasury']]);
    }

    /**
     * @param  list<array{class-string, array<string, mixed>, string}>  $pages
     */
    private function assertOpens(array $pages): void
    {
        foreach ($pages as [$page, $parameters, $guide]) {
            Livewire::test($page, $parameters)
                ->assertActionVisible('contextualHelp')
                ->assertActionHasUrl('contextualHelp', KnowledgeBasePage::getUrl(['guia' => 'treasury.panel.'.$guide]));
        }
    }

    /**
     * @return list<string>
     */
    private function visibleGuides(UserModel $user): array
    {
        $ids = array_values(array_filter(
            $this->queries()->visibleIds($user, GuideAudience::Panel),
            static fn (string $id): bool => str_starts_with($id, 'treasury.'),
        ));
        sort($ids);

        return $ids;
    }

    private function html(UserModel $user, string $guide): string
    {
        return (string) $this->queries()->guide($user, GuideAudience::Panel, GuideId::fromString('treasury.panel.'.$guide))?->html;
    }

    private function queries(): KnowledgeQueryServiceInterface
    {
        return $this->app->make(KnowledgeQueryServiceInterface::class);
    }
}
