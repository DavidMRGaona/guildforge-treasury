<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\CreateTreasuryCategory;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\EditTreasuryCategory;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\ListTreasuryCategories;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Modules\Treasury\Tests\Support\ReadsNotices;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Catálogos → Partidas de tesorería»
 */
final class TreasuryCategoryResourceTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsNotices;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryCategoryResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
    }

    public function test_it_sits_in_the_catalogues_group_in_its_own_slot(): void
    {
        $this->assertSame(PanelNavigationGroup::Catalogues->getLabel(), TreasuryCategoryResource::getNavigationGroup());
        $this->assertSame(65, TreasuryCategoryResource::getNavigationSort());
        $this->assertSame('Partidas de tesorería', TreasuryCategoryResource::getNavigationLabel());
    }

    public function test_every_line_kind_and_refusal_has_its_text(): void
    {
        foreach (ModelLine::cases() as $line) {
            $this->assertStringNotContainsString('treasury::', TreasuryCategoryResource::lineName($line));
        }

        $texts = [
            ...array_map(static fn (CategoryType $type): string => 'categories.types.'.$type->value, CategoryType::cases()),
            ...array_map(static fn (EquityKind $kind): string => 'categories.equity_kinds.'.$kind->value, EquityKind::cases()),
            ...array_map(static fn (CategoryRefusal $refusal): string => 'categories.refusals.'.$refusal->value, CategoryRefusal::cases()),
            ...array_map(static fn (OpeningRefusal $refusal): string => 'opening.refusals.'.$refusal->value, OpeningRefusal::cases()),
        ];

        foreach (['es', 'en'] as $locale) {
            foreach ($texts as $text) {
                $this->assertTrue(app('translator')->hasForLocale('treasury::messages.'.$text, $locale), $locale.' '.$text);
            }
        }

        $this->assertSame('9. Otros gastos de la actividad', TreasuryCategoryResource::lineName(ModelLine::OtherCosts));
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $category = $this->named('Ventas');
        $this->actingAs($this->userWith());

        $this->assertFalse(TreasuryCategoryResource::canViewAny());
        Livewire::test(ListTreasuryCategories::class)->assertForbidden();
        Livewire::test(EditTreasuryCategory::class, ['record' => $category->id])->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onlySee(): array
    {
        return ['seeing' => [TreasuryPermissions::VIEW_ANY], 'closing' => [TreasuryPermissions::CLOSE]];
    }

    #[DataProvider('onlySee')]
    public function test_whoever_does_not_manage_them_only_looks(string $permission): void
    {
        $category = $this->named('Alquiler del local');
        $this->actingAs($this->userWith($permission));

        Livewire::test(ListTreasuryCategories::class)
            ->assertCanSeeTableRecords([$category])
            ->assertSee('9. Otros gastos de la actividad');
        Livewire::test(CreateTreasuryCategory::class)->assertForbidden();
        Livewire::test(EditTreasuryCategory::class, ['record' => $category->id])->assertForbidden();
        $this->assertFalse(TreasuryCategoryResource::canDelete($category));
    }

    public function test_an_expense_is_added_on_a_line_of_its_type(): void
    {
        Livewire::test(CreateTreasuryCategory::class)
            ->fillForm(['name' => ' Trofeos ', 'type' => 'expense', 'model_line' => 'non_monetary_aid', 'is_prize' => true])
            ->assertFormFieldHidden('equity_kind')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_categories', ['name' => 'Trofeos', 'type' => 'expense', 'model_line' => 'non_monetary_aid', 'is_prize' => true]);

        Livewire::test(CreateTreasuryCategory::class)
            ->fillForm(['name' => 'Rifa', 'type' => 'income', 'model_line' => 'supplies'])
            ->call('create')
            ->assertHasFormErrors(['model_line']);
        $this->assertDatabaseMissing('treasury_categories', ['name' => 'Rifa']);
    }

    public function test_a_loan_is_added_saying_what_it_is(): void
    {
        Livewire::test(CreateTreasuryCategory::class)
            ->fillForm(['name' => 'Préstamo', 'type' => 'equity'])
            ->assertFormFieldHidden('model_line')
            ->assertFormFieldHidden('is_prize')
            ->call('create')
            ->assertHasFormErrors(['equity_kind' => 'required'])
            ->fillForm(['equity_kind' => 'loan'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_categories', ['name' => 'Préstamo', 'type' => 'equity', 'equity_kind' => 'loan', 'model_line' => null]);
    }

    public function test_a_name_taken_is_said_beside_its_field(): void
    {
        Livewire::test(CreateTreasuryCategory::class)
            ->fillForm(['name' => 'DONACIONES', 'type' => 'income', 'model_line' => 'other_income'])
            ->call('create')
            ->assertHasFormErrors(['name' => 'Ya hay otra partida con este nombre.']);
    }

    public function test_a_reserved_one_is_only_renamed(): void
    {
        $fees = $this->named('Cuotas de asociados');

        Livewire::test(ListTreasuryCategories::class)->assertActionHidden(TestAction::make(DeleteAction::class)->table($fees));
        $page = Livewire::test(EditTreasuryCategory::class, ['record' => $fees->id])
            ->assertFormFieldDisabled('type')
            ->assertFormFieldDisabled('model_line')
            ->assertFormFieldHidden('is_active')
            ->fillForm(['name' => 'Cuotas'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['Cuotas', 'membership_fees'], [$fees->refresh()->name, $fees->model_line]);

        // Forged past the disabled field
        $page->set('data.model_line', 'other_income')->call('save')->assertHasFormErrors(['type']);
        $this->assertSame('membership_fees', $fees->refresh()->model_line);
    }

    public function test_one_of_the_opening_keeps_its_type(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 10)]));
        $loan = $this->named('Préstamo');

        Livewire::test(ListTreasuryCategories::class)->assertActionHidden(TestAction::make(DeleteAction::class)->table($loan));
        Livewire::test(EditTreasuryCategory::class, ['record' => $loan->id])
            ->assertFormFieldDisabled('type')
            ->assertFormFieldDisabled('equity_kind')
            ->fillForm(['name' => 'Préstamo de la federación'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['Préstamo de la federación', 'loan'], [$loan->refresh()->name, $loan->equity_kind]);
    }

    public function test_an_unused_one_is_deleted_with_the_box_ticked(): void
    {
        $sales = $this->named('Ventas');

        Livewire::test(ListTreasuryCategories::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($sales), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertDatabaseHas('treasury_categories', ['id' => $sales->id]);

        Livewire::test(ListTreasuryCategories::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($sales), ['confirmation' => true]);
        $this->assertDatabaseMissing('treasury_categories', ['id' => $sales->id]);
    }

    public function test_the_deletion_stays_open_when_a_change_of_type_takes_its_row_out_of_the_filter(): void
    {
        $sales = $this->named('Ventas');
        $list = Livewire::test(ListTreasuryCategories::class)->filterTable('type', CategoryType::Income->value)->mountAction(TestAction::make(DeleteAction::class)->table($sales));
        $this->editCategory($sales->id, new CategoryDataDTO('Ventas', CategoryType::Expense, ModelLine::OtherCosts));

        $list->setActionData(['confirmation' => true])->callMountedAction();
        $this->assertModelMissing($sales);
    }

    public function test_a_page_left_open_undoes_nothing_somebody_else_changed_meanwhile(): void
    {
        $sales = $this->named('Ventas');
        $page = Livewire::test(EditTreasuryCategory::class, ['record' => $sales->id])->fillForm(['name' => 'Tienda']);
        $this->editCategory($sales->id, new CategoryDataDTO('Barra', CategoryType::Income, ModelLine::Trading));

        $page->call('save')->assertNotified('Alguien ha cambiado la partida mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.');

        $this->assertSame('Barra', $sales->refresh()->name);
    }

    public function test_whoever_stops_managing_with_the_deletion_open_deletes_nothing(): void
    {
        $sales = $this->named('Ventas');
        $row = TestAction::make(DeleteAction::class)->table($sales);

        foreach ([
            [fn () => Livewire::test(ListTreasuryCategories::class), $row],
            [fn () => Livewire::test(EditTreasuryCategory::class, ['record' => $sales->id]), DeleteAction::class],
        ] as [$open, $action]) {
            $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
            $this->actingAs($user);
            $page = $open()->mountAction($action)->fillForm(['confirmation' => true]);

            $this->stopManaging($user);
            $this->assertTrue(TreasuryCategoryResource::canViewAny());

            // What the browser sends when the dialog is confirmed
            $page->call('callMountedAction');
            $this->assertDatabaseHas('treasury_categories', ['id' => $sales->id]);
        }

        // The same dialogs, by somebody who still manages them
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        Livewire::test(ListTreasuryCategories::class)->mountAction($row)->fillForm(['confirmation' => true])->call('callMountedAction');
        $this->assertDatabaseMissing('treasury_categories', ['id' => $sales->id]);
        $insurance = $this->named('Seguros');
        Livewire::test(EditTreasuryCategory::class, ['record' => $insurance->id])->mountAction(DeleteAction::class)->fillForm(['confirmation' => true])->call('callMountedAction');
        $this->assertDatabaseMissing('treasury_categories', ['id' => $insurance->id]);
    }

    public function test_only_what_the_history_may_tell_asks_for_no_names_of_people(): void
    {
        $hint = 'No escribas nombres de personas: el historial los guarda.';

        Livewire::test(CreateTreasuryCategory::class)
            ->assertDontSee($hint)
            ->fillForm(['type' => 'equity'])
            ->assertSee($hint);
    }

    public function test_one_row_that_makes_no_sense_does_not_take_the_list_down(): void
    {
        $sales = $this->named('Ventas');
        // Written around the module: an expense on a line of income
        TreasuryCategoryModel::query()->whereKey($sales->id)->update(['type' => 'expense', 'model_line' => null]);

        Livewire::test(ListTreasuryCategories::class)->searchTable('Ventas')->assertCanSeeTableRecords([$sales->refresh()]);

        // And one of a kind of equity there is not
        TreasuryCategoryModel::query()->whereKey($sales->id)->update(['type' => 'equity', 'equity_kind' => 'shares']);
        Livewire::test(ListTreasuryCategories::class)->searchTable('Ventas')->assertCanSeeTableRecords([$sales->refresh()]);
    }

    public function test_one_with_entries_is_not_offered_to_be_deleted(): void
    {
        $this->firstYear('2026-01-01', $this->opening([$this->anAccount()->id => 100_000]));
        $rent = $this->named('Alquiler del local');
        $row = TestAction::make(DeleteAction::class)->table($rent);
        Livewire::test(ListTreasuryCategories::class)->searchTable($rent->name)->assertActionVisible($row);

        $this->anEntry(on: '2026-02-01', categoryId: $rent->id);

        Livewire::test(ListTreasuryCategories::class)->searchTable($rent->name)->assertActionHidden($row);
        Livewire::test(EditTreasuryCategory::class, ['record' => $rent->id])->assertActionHidden(DeleteAction::class);
    }

    public function test_one_deleted_while_its_change_waits_is_told(): void
    {
        $sales = $this->named('Ventas');
        $page = Livewire::test(EditTreasuryCategory::class, ['record' => $sales->id])->fillForm(['name' => 'Tienda']);
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(static function () use ($sales): void {
            TreasuryCategoryModel::query()->whereKey($sales->id)->delete();
        }));

        $page->call('save')->assertNotified('La partida ya no existe: alguien la ha borrado.');
    }

    public function test_whoever_deletes_one_from_its_page_is_not_told_that_somebody_did(): void
    {
        $record = $this->named('Ventas');

        Livewire::test(EditTreasuryCategory::class, ['record' => $record->id])
            ->callAction(DeleteAction::class, ['confirmation' => true])
            ->assertRedirect(TreasuryCategoryResource::getUrl());
        $this->assertSame([__('filament-actions::delete.single.notifications.deleted.title')], $this->notices());
        $this->assertDatabaseMissing('treasury_categories', ['id' => $record->id]);
    }

    public function test_one_deleted_while_its_page_was_open_is_told_and_leads_to_the_list(): void
    {
        $record = $this->named('Ventas');
        $page = Livewire::test(EditTreasuryCategory::class, ['record' => $record->id])->fillForm(['name' => 'Otro']);
        TreasuryCategoryModel::query()->whereKey($record->id)->delete();

        $page->call('save')->assertRedirect(TreasuryCategoryResource::getUrl())->assertNotified('La partida ya no existe: alguien la ha borrado.');
    }

    public function test_whoever_stops_managing_with_a_page_open_changes_nothing(): void
    {
        $sales = $this->named('Ventas');
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $create = Livewire::test(CreateTreasuryCategory::class)->fillForm(['name' => 'Otra', 'model_line' => 'supplies']);
        $edit = Livewire::test(EditTreasuryCategory::class, ['record' => $sales->id])->fillForm(['name' => 'Otra']);

        $this->stopManaging($user);
        $this->assertTrue(TreasuryCategoryResource::canViewAny());

        $create->call('create')->assertForbidden();
        $edit->call('save')->assertForbidden();
        $this->assertDatabaseMissing('treasury_categories', ['name' => 'Otra']);
    }

    public function test_a_read_only_impersonation_changes_nothing(): void
    {
        $sales = $this->named('Ventas');
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');
        $refused = __('filament.impersonation_read_only.refused', ['name' => 'Marta']);

        Livewire::test(CreateTreasuryCategory::class)->fillForm(['name' => 'Otra', 'model_line' => 'supplies'])->call('create')->assertNotified($refused);
        Livewire::test(EditTreasuryCategory::class, ['record' => $sales->id])->fillForm(['name' => 'Otra'])->call('save')->assertNotified($refused);
        Livewire::test(ListTreasuryCategories::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($sales), ['confirmation' => true])
            ->assertNotified($refused);

        $this->assertDatabaseHas('treasury_categories', ['id' => $sales->id, 'name' => 'Ventas']);
    }

    private function named(string $name): TreasuryCategoryModel
    {
        return TreasuryCategoryModel::query()->where('name', $name)->sole();
    }
}
