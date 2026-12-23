<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\BudgetRefusal;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;
use Modules\Treasury\Domain\Exceptions\BudgetRefusedException;
use Modules\Treasury\Domain\Exceptions\CategoryRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

final class BudgetServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    private BudgetOwner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->year = $this->firstYear();
        $this->owner = BudgetOwner::fiscalYear($this->year->id);
    }

    public function test_a_draft_is_prepared_and_approved_leaving_its_trace(): void
    {
        $actor = UserModel::factory()->create()->id;
        $this->assertSame([BudgetSource::Blank], $this->service()->sources($this->owner));
        $this->service()->startDraft($this->owner, BudgetSource::Blank, $actor);
        $this->assertSame([], $this->service()->sources($this->owner));
        $this->saveDraft($this->owner, ['Donaciones' => 50_000], $actor);
        $this->saveDraft($this->owner, ['Donaciones' => 50_000], $actor);
        $approved = $this->approveBudget($this->year, '2026-06-15', ' Acta 1/2026 ', $actor);

        $this->assertNull($this->budgets()->draftOf($this->owner));
        $this->assertEquals($approved, $this->budgets()->currentOf($this->owner));
        $this->assertSame([1, 'Acta 1/2026', 'Donaciones'], [$approved->version, $approved->minutes, $approved->lines[$this->usual('Donaciones')]->categoryName]);
        $this->assertDatabaseHas('treasury_budgets', ['id' => $approved->id, 'status' => 'approved', 'decided_by' => $actor]);
        $this->assertSame([
            ['created', $actor, ['budget_version: - → 1']],
            ['updated', $actor, ['budget_amount Donaciones: - → 50000']],
            ['approved', $actor, ['budget_version: - → 1', 'assembly_on: - → 2026-06-15', 'minutes: - → Acta 1/2026']],
        ], $this->history(ChangeSubject::Budget, $this->year->id));
    }

    public function test_what_was_approved_stays_and_another_version_follows_it(): void
    {
        $this->aDraft($this->owner);
        $first = $this->approveBudget($this->year);

        // Nothing is left to be changed: it is another version that is prepared
        $this->assertRefused(BudgetRefusal::NoDraft, fn () => $this->saveDraft($this->owner, ['Donaciones' => 1]));
        $this->assertRefused(BudgetRefusal::NoDraft, fn () => $this->approveBudget($this->year));
        $this->assertRefused(BudgetRefusal::NoDraft, fn () => $this->deleteDraft($this->owner));
        $this->assertSame([BudgetSource::Current, BudgetSource::Blank], $this->service()->sources($this->owner));

        $second = $this->service()->startDraft($this->owner, BudgetSource::Current, null)->draft;
        $this->assertSame([2, 50_000], [$second->version, $second->lines[$this->usual('Donaciones')]->amount->cents]);
        $this->assertRefused(BudgetRefusal::DraftExists, fn () => $this->service()->startDraft($this->owner, BudgetSource::Blank, null));
        $this->saveDraft($this->owner, ['Donaciones' => 70_000]);
        // Until it is approved, the one before is in force
        $this->assertEquals($first, $this->budgets()->currentOf($this->owner));

        $this->assertRefused(BudgetRefusal::AssemblyInFuture, fn () => $this->approveBudget($this->year, '2026-06-16'));
        $this->approveBudget($this->year, '2026-03-14');
        $this->assertSame([2, 1], array_map(static fn (Budget $budget): int => $budget->version, $this->budgets()->of($this->owner)));
        $this->assertEquals($first, $this->budgets()->of($this->owner)[1]);
    }

    public function test_the_last_version_is_in_force_whatever_the_days_of_the_assemblies(): void
    {
        $this->aDraft($this->owner, ['Donaciones' => 1]);
        // Mistyped, and put right with another version of an earlier day
        $this->approveBudget($this->year, '2026-06-14');
        $this->aDraft($this->owner, ['Donaciones' => 70_000]);
        $this->approveBudget($this->year, '2026-03-14');

        $this->assertSame(2, $this->budgets()->currentOf($this->owner)?->version);
        $this->assertSame(
            [[2, '2026-03-14'], [1, '2026-06-14']],
            array_map(static fn (Budget $budget): array => [$budget->version, $budget->assemblyOn?->format('Y-m-d')], $this->budgets()->of($this->owner)),
        );
        $this->assertSame(70_000, app(SettlementServiceInterface::class)->ofYear($this->year->id)->planned(CategoryType::Income)?->cents);

        $current = $this->service()->startDraft($this->owner, BudgetSource::Current, null)->draft;
        $next = $this->service()->startDraft(BudgetOwner::fiscalYear(app(FiscalYearServiceInterface::class)->openNext(null)->id), BudgetSource::PreviousYear, null)->draft;
        foreach ([$current, $next] as $copy) {
            $this->assertSame(70_000, $copy->lines[$this->usual('Donaciones')]->amount->cents);
        }
    }

    public function test_the_names_approved_do_not_follow_the_catalogue(): void
    {
        $rent = $this->usual('Alquiler del local');
        $this->aDraft($this->owner);
        $this->approveBudget($this->year);
        $this->editCategory($rent, new CategoryDataDTO('Sede', CategoryType::Expense, ModelLine::OtherCosts));

        $this->assertSame('Alquiler del local', $this->budgets()->currentOf($this->owner)?->lines[$rent]->categoryName);
    }

    public function test_only_what_was_read_is_saved_or_approved(): void
    {
        $draft = $this->aDraft($this->owner);
        $read = $this->readDraft($this->owner);
        $this->saveDraft($this->owner, ['Donaciones' => 1]);

        $this->assertRefused(BudgetRefusal::ChangedMeanwhile, fn () => $this->service()->saveDraft($this->owner, [], $read, null));
        $this->assertRefused(BudgetRefusal::ChangedMeanwhile, fn () => $this->service()->deleteDraft($this->owner, $read, null));
        $this->assertRefused(BudgetRefusal::ChangedMeanwhile, fn () => $this->service()->approve($this->year->id, new DateTimeImmutable('2026-03-14'), 'Acta', $read, null));

        // A name is part of what is approved
        $read = $this->readDraft($this->owner);
        $this->editCategory($this->usual('Donaciones'), new CategoryDataDTO('Regalos', CategoryType::Income, ModelLine::GrantsAndDonations));
        $this->assertRefused(BudgetRefusal::ChangedMeanwhile, fn () => $this->service()->approve($this->year->id, new DateTimeImmutable('2026-03-14'), 'Acta', $read, null));
        $this->assertDatabaseHas('treasury_budgets', ['id' => $draft->id, 'status' => 'draft']);
    }

    public function test_the_draft_of_another_version_is_not_deleted_for_the_one_read(): void
    {
        $this->aDraft($this->owner);
        $read = $this->readDraft($this->owner);
        $this->approveBudget($this->year);
        $this->service()->startDraft($this->owner, BudgetSource::Current, null);

        $this->assertRefused(BudgetRefusal::ChangedMeanwhile, fn () => $this->service()->deleteDraft($this->owner, $read, null));
        $this->assertSame(2, $this->budgets()->draftOf($this->owner)?->version);
    }

    public function test_the_assembly_of_today_is_the_display_zone_s(): void
    {
        $this->aDraft($this->owner);
        // Half past midnight of the 16th in Madrid
        $this->travelTo('2026-06-15 22:30:00 UTC');

        $this->assertRefused(BudgetRefusal::AssemblyInFuture, fn () => $this->approveBudget($this->year, '2026-06-17'));
        $this->assertSame('2026-06-16', $this->approveBudget($this->year, '2026-06-16')->assemblyOn?->format('Y-m-d'));
    }

    public function test_a_reopened_year_takes_changes_to_its_budget_again(): void
    {
        $this->aDraft($this->owner);
        $this->closed($this->year);
        app(FiscalYearServiceInterface::class)->reopen($this->year->id);
        $this->saveDraft($this->owner, ['Donaciones' => 1]);

        $this->assertSame(1, $this->approveBudget($this->year)->version);
        $this->assertSame([BudgetSource::Current, BudgetSource::Blank], $this->service()->sources($this->owner));
    }

    public function test_what_an_approved_budget_names_is_neither_deleted_nor_changes_its_type(): void
    {
        $category = $this->aCategory('Nueva');
        $this->aDraft($this->owner, ['Nueva' => 100]);
        $this->approveBudget($this->year);
        $inBudget = static fn (Throwable $e): bool => $e instanceof CategoryRefusedException && $e->reason === CategoryRefusal::InBudget;

        $this->assertThrows(fn () => app(CategoryServiceInterface::class)->delete($category->id), $inBudget);
        $this->assertThrows(fn () => $this->editCategory($category->id, new CategoryDataDTO('Nueva', CategoryType::Income, ModelLine::OtherIncome)), $inBudget);
    }

    public function test_a_budget_that_says_nothing_is_not_decided(): void
    {
        $this->service()->startDraft($this->owner, BudgetSource::Blank, null);
        $activity = $this->anActivity();
        $this->service()->startDraft(BudgetOwner::activity($activity->id), BudgetSource::Blank, null);

        $this->assertRefused(BudgetRefusal::IsEmpty, fn () => $this->approveBudget($this->year));
        $this->assertRefused(BudgetRefusal::IsEmpty, fn () => $this->fixBudget($activity));
    }

    public function test_only_what_is_active_and_income_or_expense_is_budgeted(): void
    {
        $loan = $this->anEquityCategory();
        $off = $this->aCategory('Antigua', isActive: false);
        $this->aDraft($this->owner);

        foreach ([$loan->id, $off->id, '0190a000-0000-7000-8000-000000000000'] as $categoryId) {
            $this->assertRefused(BudgetRefusal::CategoryUnavailable, fn () => $this->service()->saveDraft($this->owner, [$categoryId => Money::fromCents(1)], $this->readDraft($this->owner), null));
        }
    }

    public function test_a_category_switched_off_goes_on_in_the_same_budget_and_not_in_another_year(): void
    {
        $category = $this->aCategory('Antigua');
        $off = new CategoryDataDTO('Antigua', CategoryType::Expense, ModelLine::OtherCosts, isActive: false);
        $this->aDraft($this->owner, ['Donaciones' => 100, 'Antigua' => 200]);
        $this->editCategory($category->id, $off);
        // It had it, so it is kept and may be decided
        $this->saveDraft($this->owner, ['Donaciones' => 100, 'Antigua' => 300]);
        $this->approveBudget($this->year);
        $another = $this->service()->startDraft($this->owner, BudgetSource::Current, null);
        $this->assertSame([[], true], [$another->leftOut, isset($another->draft->lines[$category->id])]);

        $next = BudgetOwner::fiscalYear(app(FiscalYearServiceInterface::class)->openNext(null)->id);
        $this->assertSame([BudgetSource::PreviousYear, BudgetSource::Blank], $this->service()->sources($next));
        $copied = $this->service()->startDraft($next, BudgetSource::PreviousYear, null);
        $this->assertSame([1, ['Antigua'], [$this->usual('Donaciones')]], [$copied->draft->version, $copied->leftOut, array_keys($copied->draft->lines)]);
    }

    public function test_there_is_nothing_to_copy_from_a_year_with_no_approved_budget(): void
    {
        $this->aDraft($this->owner);
        $next = BudgetOwner::fiscalYear(app(FiscalYearServiceInterface::class)->openNext(null)->id);

        $this->assertSame([BudgetSource::Blank], $this->service()->sources($next));
        $this->assertRefused(BudgetRefusal::NothingToCopy, fn () => $this->service()->startDraft($next, BudgetSource::PreviousYear, null));
        $this->assertRefused(BudgetRefusal::NothingToCopy, fn () => $this->service()->startDraft($next, BudgetSource::Current, null));
    }

    public function test_nothing_is_written_once_the_year_is_closed_but_a_draft_left_behind_is_deleted(): void
    {
        $this->aDraft($this->owner);
        $years = app(FiscalYearServiceInterface::class);

        foreach ([[$years->close(...), BudgetRefusal::YearClosed], [$years->approve(...), BudgetRefusal::YearApproved]] as [$move, $reason]) {
            $move($this->year->id);
            $this->assertSame([], $this->service()->sources($this->owner));
            $this->assertRefused($reason, fn () => $this->service()->startDraft($this->owner, BudgetSource::Blank, null));
            $this->assertRefused($reason, fn () => $this->saveDraft($this->owner, ['Donaciones' => 1]));
            $this->assertRefused($reason, fn () => $this->approveBudget($this->year));
        }

        $this->deleteDraft($this->owner);
        $this->assertDatabaseCount('treasury_budgets', 0);
        $this->assertDatabaseCount('treasury_budget_lines', 0);
        $this->assertSame(
            ['deleted', null, ['budget_version: 1 → -', 'budget_amount Donaciones: 50000 → -', 'budget_amount Alquiler del local: 30000 → -']],
            $this->history(ChangeSubject::Budget, $this->year->id)[2],
        );
    }

    public function test_that_of_an_activity_is_fixed_whatever_the_year_and_not_while_it_is_archived(): void
    {
        $activity = $this->anActivity();
        $owner = BudgetOwner::activity($activity->id);
        $this->closed($this->year);
        $this->aDraft($owner);
        $this->assertSame(1, $this->fixBudget($activity)->version);
        $this->aDraft($owner, source: BudgetSource::Current);

        app(ActivityServiceInterface::class)->archive($activity->id, null);
        $this->assertRefused(BudgetRefusal::ActivityArchived, fn () => $this->fixBudget($activity));
        $this->assertRefused(BudgetRefusal::ActivityArchived, fn () => $this->saveDraft($owner, ['Donaciones' => 1]));
        $this->deleteDraft($owner);
        $this->assertRefused(BudgetRefusal::ActivityArchived, fn () => $this->service()->startDraft($owner, BudgetSource::Blank, null));
        $this->assertSame(['created', 'updated', 'fixed', 'created', 'deleted'], array_column($this->history(ChangeSubject::Budget, $activity->id), 0));
    }

    public function test_what_a_budget_names_is_not_deleted_even_in_a_draft(): void
    {
        $category = $this->aCategory('Nueva');
        $activity = $this->anActivity();
        $this->aDraft($this->owner, ['Nueva' => 100]);
        $this->service()->startDraft(BudgetOwner::activity($activity->id), BudgetSource::Blank, null);
        $categories = app(CategoryServiceInterface::class);

        $this->assertThrows(fn () => $categories->delete($category->id), static fn (Throwable $e): bool => $e instanceof CategoryRefusedException && $e->reason === CategoryRefusal::InBudget);
        $this->assertThrows(
            fn () => $this->editCategory($category->id, new CategoryDataDTO('Nueva', CategoryType::Equity, equityKind: EquityKind::Loan)),
            static fn (Throwable $e): bool => $e instanceof CategoryRefusedException && $e->reason === CategoryRefusal::InBudget,
        );
        $this->assertThrows(fn () => app(ActivityServiceInterface::class)->delete($activity->id, null), static fn (Throwable $e): bool => $e instanceof ActivityRefusedException && $e->reason === ActivityRefusal::HasBudget);
        $this->assertThrows(fn () => app(FiscalYearServiceInterface::class)->delete($this->year->id, null), static fn (Throwable $e): bool => $e instanceof FiscalYearRefusedException && $e->reason === FiscalYearRefusal::HasBudget);

        $this->deleteDraft($this->owner);
        $categories->delete($category->id);
        $this->assertDatabaseMissing('treasury_categories', ['id' => $category->id]);
    }

    /**
     * @param  callable(): mixed  $write
     */
    private function assertRefused(BudgetRefusal $reason, callable $write): void
    {
        $this->assertThrows($write(...), static fn (Throwable $e): bool => $e instanceof BudgetRefusedException && $e->reason === $reason);
    }

    private function service(): BudgetServiceInterface
    {
        return app(BudgetServiceInterface::class);
    }

    private function budgets(): BudgetRepositoryInterface
    {
        return app(BudgetRepositoryInterface::class);
    }
}
