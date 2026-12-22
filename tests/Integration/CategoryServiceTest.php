<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Exceptions\CategoryRefusedException;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Services\UsualCategories;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

final class CategoryServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_enabling_the_module_creates_the_usual_ones(): void
    {
        $this->assertSame(23, TreasuryCategoryModel::query()->count());
        $this->assertSame(['Premios en especie', 'Premios en metálico'], TreasuryCategoryModel::query()->where('is_prize', true)->orderBy('name')->pluck('name')->all());
        $this->assertDatabaseHas('treasury_categories', ['name' => 'Cuotas de asociados', 'reserved' => 'membership_fees', 'type' => 'income', 'model_line' => 'membership_fees']);
        $this->assertDatabaseHas('treasury_categories', ['name' => 'Subvenciones de la actividad', 'reserved' => 'grants', 'model_line' => 'grants_and_donations']);
        $this->assertDatabaseHas('treasury_categories', ['name' => 'Comisiones bancarias', 'type' => 'expense', 'model_line' => 'other_costs', 'is_active' => true]);
    }

    public function test_what_was_deleted_or_renamed_never_comes_back(): void
    {
        $sales = TreasuryCategoryModel::query()->where('name', 'Ventas')->sole();
        $this->categories()->delete($sales->id);
        $fees = $this->reserved(ReservedCategory::MembershipFees);
        $this->editCategory($fees->id, new CategoryDataDTO('Cuotas de socios', CategoryType::Income, ModelLine::MembershipFees));

        app(UsualCategories::class)->create();

        $this->assertSame(22, TreasuryCategoryModel::query()->count());
        $this->assertDatabaseMissing('treasury_categories', ['name' => 'Ventas']);
        $this->assertSame('Cuotas de socios', $this->reserved(ReservedCategory::MembershipFees)->name->value);
    }

    public function test_the_association_s_own_names_are_respected(): void
    {
        TreasuryCategoryModel::query()->delete();
        $sales = $this->aCategory('VENTAS', ModelLine::OtherIncome);
        $loan = $this->anEquityCategory('Cuotas de asociados');

        app(UsualCategories::class)->create();

        $this->assertDatabaseHas('treasury_categories', ['id' => $sales->id, 'model_line' => 'other_income']);
        $this->assertDatabaseMissing('treasury_categories', ['name' => 'Ventas']);
        $this->assertDatabaseHas('treasury_categories', ['id' => $loan->id, 'reserved' => null]);
        $this->assertSame('Cuotas de asociados (2)', $this->reserved(ReservedCategory::MembershipFees)->name->value);
    }

    public function test_one_is_added_changed_and_deleted(): void
    {
        $category = $this->aCategory(' Local ');
        $this->assertSame('Local', $category->name->value);

        $this->editCategory($category->id, new CategoryDataDTO('Entradas', CategoryType::Income, ModelLine::UserContributions, isActive: false));

        $this->assertDatabaseHas('treasury_categories', ['id' => $category->id, 'name' => 'Entradas', 'type' => 'income', 'model_line' => 'user_contributions', 'is_active' => false]);
        $this->categories()->delete($category->id);
        $this->assertDatabaseMissing('treasury_categories', ['id' => $category->id]);
    }

    public function test_what_does_not_go_with_its_type_is_left_out(): void
    {
        $loan = $this->categories()->create(new CategoryDataDTO('Préstamo', CategoryType::Equity, ModelLine::Supplies, EquityKind::Loan, isPrize: true));
        $sales = $this->categories()->create(new CategoryDataDTO('Rifa', CategoryType::Income, ModelLine::Trading, EquityKind::Loan, isPrize: true));

        $this->assertSame([null, EquityKind::Loan, false], [$loan->line, $loan->equityKind, $loan->isPrize]);
        $this->assertSame([ModelLine::Trading, null, false], [$sales->line, $sales->equityKind, $sales->isPrize]);

        $this->expectException(InvalidArgumentException::class);
        $this->categories()->create(new CategoryDataDTO('Sin línea', CategoryType::Expense));
    }

    public function test_names_are_never_repeated(): void
    {
        $category = $this->aCategory('Local');

        $this->assertRefused(CategoryRefusal::NameTaken, fn () => $this->aCategory('LOCAL'));
        $this->assertRefused(CategoryRefusal::NameTaken, fn () => $this->editCategory($category->id, new CategoryDataDTO('donaciones', CategoryType::Expense, ModelLine::OtherCosts)));
        $this->assertSame('local', $this->editCategory($category->id, new CategoryDataDTO('local', CategoryType::Expense, ModelLine::OtherCosts))->name->value);
    }

    public function test_a_reserved_one_is_only_renamed(): void
    {
        $fees = $this->reserved(ReservedCategory::MembershipFees);

        $this->assertRefused(CategoryRefusal::Reserved, fn () => $this->categories()->delete($fees->id));
        $this->assertRefused(CategoryRefusal::Reserved, fn () => $this->editCategory($fees->id, new CategoryDataDTO('Cuotas', CategoryType::Income, ModelLine::OtherIncome)));
        $this->assertRefused(CategoryRefusal::Reserved, fn () => $this->editCategory($fees->id, new CategoryDataDTO('Cuotas', CategoryType::Expense, ModelLine::OtherCosts)));
        $this->assertRefused(CategoryRefusal::Reserved, fn () => $this->editCategory($fees->id, new CategoryDataDTO('Cuotas', CategoryType::Income, ModelLine::MembershipFees, isActive: false)));
        $this->editCategory($fees->id, new CategoryDataDTO('Cuotas', CategoryType::Income, ModelLine::MembershipFees));

        $this->assertDatabaseHas('treasury_categories', ['id' => $fees->id, 'name' => 'Cuotas', 'reserved' => 'membership_fees', 'is_active' => true]);
    }

    public function test_one_of_the_opening_keeps_its_type_and_is_not_deleted(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening([$bank->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 10)]));
        $loan = TreasuryCategoryModel::query()->where('type', 'equity')->sole();

        $this->assertRefused(CategoryRefusal::InOpening, fn () => $this->categories()->delete($loan->id));
        $this->assertRefused(CategoryRefusal::InOpening, fn () => $this->editCategory($loan->id, new CategoryDataDTO('Préstamo', CategoryType::Equity, equityKind: EquityKind::Deposit)));
        $this->editCategory($loan->id, new CategoryDataDTO('Préstamo de la federación', CategoryType::Equity, equityKind: EquityKind::Loan));

        $this->assertSame('Préstamo de la federación', $loan->refresh()->name);
    }

    public function test_a_change_made_on_an_older_reading_undoes_nothing(): void
    {
        $category = $this->aCategory('Local');
        $this->editCategory($category->id, new CategoryDataDTO('Local', CategoryType::Expense, ModelLine::Supplies));

        $this->assertRefused(CategoryRefusal::ChangedMeanwhile, fn () => $this->categories()->update($category->id, new CategoryDataDTO('Sede', CategoryType::Expense, ModelLine::OtherCosts), $category->fingerprint()));

        $this->assertDatabaseHas('treasury_categories', ['id' => $category->id, 'name' => 'Local', 'model_line' => 'supplies']);
    }

    private function categories(): CategoryServiceInterface
    {
        return app(CategoryServiceInterface::class);
    }

    private function reserved(ReservedCategory $reserved): Category
    {
        $category = app(CategoryRepositoryInterface::class)->reserved($reserved);
        $this->assertInstanceOf(Category::class, $category);

        return $category;
    }

    private function assertRefused(CategoryRefusal $reason, callable $write): void
    {
        try {
            $write();
            $this->fail('It should be refused');
        } catch (CategoryRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
