<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Enums\NameTreatment;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Infrastructure\Names\NameRewriter;
use Modules\Treasury\Infrastructure\Names\StoredTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryWriteOffModel;

/**
 * The texts that say a name as «Quitar un nombre» shows them: what they say, where they are, what to
 * think of before changing them, and where to see the thing
 */
final class NameMatches
{
    /** What is shown of a long text on each side of the name */
    private const int AROUND = 120;

    /** @var array<string, class-string<Model>> table => what tells more of its rows */
    private const array MODELS = [
        'treasury_entries' => TreasuryEntryModel::class,
        'treasury_vouchers' => TreasuryVoucherModel::class,
        'treasury_payments' => TreasuryPaymentModel::class,
        'treasury_pendings' => TreasuryPendingModel::class,
        'treasury_write_offs' => TreasuryWriteOffModel::class,
        'treasury_budgets' => TreasuryBudgetModel::class,
        'treasury_budget_lines' => TreasuryBudgetLineModel::class,
        'treasury_balance_checks' => TreasuryBalanceCheckModel::class,
        'treasury_annual_accounts' => TreasuryAnnualAccountsModel::class,
        'treasury_statement_lines' => TreasuryStatementLineModel::class,
        'treasury_changes' => TreasuryChangeModel::class,
    ];

    /** @var array<string, array<string, Model>> table => id => row, read at once */
    private array $rows = [];

    /** @var array<string, string> label of each fiscal year, by id */
    private array $years = [];

    /** @var array<string, string> name of each activity with a budget among them, by id */
    private array $activities = [];

    /** @var array<string, Money>|null what is left of each loan, deposit or money of others */
    private ?array $owed = null;

    private function __construct() {}

    /**
     * @param  list<NameMatchDTO>  $matches
     * @return array<string, array{text: string, place: string, warning: string|null, url: string|null, is_by_hand: bool}> by NameMatchDTO::key()
     */
    public static function rows(array $matches, SearchedName $name): array
    {
        $shown = new self;
        $shown->read($matches);
        $rewriter = app(NameRewriter::class);
        $rows = [];

        foreach ($matches as $match) {
            $treatment = $match->place->treatment();
            $byHand = match (true) {
                $match->isUnreadable => 'unreadable',
                $treatment === NameTreatment::ByHand => 'by_hand',
                $treatment === NameTreatment::Replaced && $rewriter->rewritten($match, $name) === null => 'does_not_fit',
                default => null,
            };
            $rows[$match->key()] = [
                'text' => $match->isUnreadable ? mb_substr($match->text, 0, 2 * self::AROUND) : $name->excerptOf($match->text, self::AROUND),
                'place' => implode(' · ', array_filter([self::placeOf($match->place), $shown->detailOf($match)])),
                'warning' => $byHand === null ? $shown->warningOf($match) : $shown->text('warnings.'.$byHand),
                'url' => $shown->urlOf($match),
                'is_by_hand' => $byHand !== null,
            ];
        }

        return $rows;
    }

    public static function placeOf(TextPlace $place): string
    {
        return (string) __('treasury::personal_data.removal.places.'.$place->value);
    }

    /**
     * @param  list<NameMatchDTO>  $matches
     */
    private function read(array $matches): void
    {
        $ids = [];

        foreach ($matches as $match) {
            $ids[StoredTexts::table($match->place)][] = $match->recordId;
        }

        foreach (array_intersect_key(self::MODELS, $ids) as $table => $model) {
            foreach ($model::query()->when($table === 'treasury_vouchers', static fn (Builder $query): Builder => $query->with('entry'))->findMany(array_unique($ids[$table])) as $row) {
                $this->rows[$table][(string) $row->getKey()] = $row;
            }
        }

        $this->years = TreasuryFiscalYearModel::query()->pluck('label', 'id')->all();
        $this->readBudgets();
    }

    /**
     * A line is of its budget, and a budget is of a year or of an activity
     */
    private function readBudgets(): void
    {
        $lines = array_filter($this->rows['treasury_budget_lines'] ?? [], static fn (Model $line): bool => $line instanceof TreasuryBudgetLineModel);
        $ids = array_unique(array_map(static fn (TreasuryBudgetLineModel $line): string => $line->budget_id, $lines));

        foreach ($ids === [] ? [] : TreasuryBudgetModel::query()->findMany($ids) as $budget) {
            $this->rows['treasury_budgets'][$budget->id] = $budget;
        }

        $activities = array_filter(array_map(static fn (Model $budget): ?string => $budget instanceof TreasuryBudgetModel ? $budget->activity_id : null, $this->rows['treasury_budgets'] ?? []));
        $this->activities = $activities === [] ? [] : TreasuryActivityModel::query()->whereKey(array_values($activities))->pluck('name', 'id')->all();
    }

    private function rowOf(NameMatchDTO $match): ?Model
    {
        $row = $this->rows[StoredTexts::table($match->place)][$match->recordId] ?? null;

        return $row instanceof TreasuryBudgetLineModel ? $this->rows['treasury_budgets'][$row->budget_id] ?? null : $row;
    }

    /**
     * The day it is of, or its fiscal year
     */
    private function detailOf(NameMatchDTO $match): ?string
    {
        $row = $this->rowOf($match);

        return match (true) {
            $row instanceof TreasuryEntryModel, $row instanceof TreasuryStatementLineModel => $row->occurred_on->format('d/m/Y'),
            $row instanceof TreasuryVoucherModel => $row->entry?->occurred_on->format('d/m/Y') ?? $this->text('waiting_voucher'),
            $row instanceof TreasuryPaymentModel => $row->paid_on?->format('d/m/Y'),
            $row instanceof TreasuryBalanceCheckModel => $row->checked_on->format('d/m/Y'),
            $row instanceof TreasuryPendingModel, $row instanceof TreasuryWriteOffModel => $this->years[$row->fiscal_year_id ?? ''] ?? null,
            $row instanceof TreasuryBudgetModel => implode(', ', array_filter([
                $this->years[$row->fiscal_year_id ?? ''] ?? $this->activities[$row->activity_id ?? ''] ?? null,
                $this->text('version', ['number' => (string) $row->version]),
            ])),
            $row instanceof TreasuryAnnualAccountsModel => implode(', ', array_filter([
                $this->years[$row->fiscal_year_id] ?? null,
                $row->assembly_on === null ? null : $this->text('approved', ['day' => $row->assembly_on->format('d/m/Y')]),
            ])),
            $row instanceof TreasuryChangeModel => implode(', ', array_filter([
                $this->text('subjects.'.$row->subject_type),
                $row->created_at === null ? null : app(TimezoneServiceInterface::class)->format($row->created_at, 'd/m/Y'),
            ])),
            default => null,
        };
    }

    private function warningOf(NameMatchDTO $match): ?string
    {
        $row = $this->rowOf($match);

        $warning = match (true) {
            $match->place === TextPlace::PaymentConcept, $match->place === TextPlace::EntryConcept && $row instanceof TreasuryEntryModel && $row->payment_id !== null => 'source',
            $row instanceof TreasuryPendingModel && $row->left()->isPositive() => 'unsettled',
            $match->place === TextPlace::CategoryName && $this->isOwed($match->recordId) => 'owed',
            default => null,
        };

        return $warning === null ? null : $this->text('warnings.'.$warning);
    }

    private function isOwed(string $categoryId): bool
    {
        $this->owed ??= app(TreasuryBalancesInterface::class)->equity();

        return isset($this->owed[$categoryId]) && $this->owed[$categoryId]->cents !== 0;
    }

    /**
     * Where to see it, for whoever has to decide; none for the history
     */
    private function urlOf(NameMatchDTO $match): ?string
    {
        $row = $this->rowOf($match);

        return match (true) {
            $row instanceof TreasuryEntryModel => TreasuryEntryResource::getUrl('view', ['record' => $row->id]),
            $row instanceof TreasuryVoucherModel && $row->entry_id !== null => TreasuryEntryResource::getUrl('view', ['record' => $row->entry_id]),
            $row instanceof TreasuryVoucherModel, $row instanceof TreasuryPaymentModel => TreasuryEntryResource::getUrl('payments'),
            $row instanceof TreasuryPendingModel => TreasuryPendingResource::getUrl('view', ['record' => $row->id]),
            $row instanceof TreasuryWriteOffModel => TreasuryPendingResource::getUrl('view', ['record' => $row->pending_id]),
            $row instanceof TreasuryBudgetModel && $row->fiscal_year_id !== null => TreasuryBudgetResource::getUrl('view', ['record' => $row->fiscal_year_id]),
            $row instanceof TreasuryBudgetModel && $row->activity_id !== null => TreasuryActivityResource::getUrl('view', ['record' => $row->activity_id]),
            $row instanceof TreasuryBalanceCheckModel => TreasuryAccountResource::getUrl('checks', ['record' => $row->account_id]),
            $row instanceof TreasuryAnnualAccountsModel => FiscalYearResource::getUrl('closing', ['record' => $row->fiscal_year_id]),
            $row instanceof TreasuryStatementLineModel => TreasuryStatementLineResource::getUrl(),
            StoredTexts::table($match->place) === 'treasury_grants' => TreasuryGrantResource::getUrl('view', ['record' => $match->recordId]),
            StoredTexts::table($match->place) === 'treasury_activities' => TreasuryActivityResource::getUrl('view', ['record' => $match->recordId]),
            StoredTexts::table($match->place) === 'treasury_categories' => TreasuryCategoryResource::getUrl('edit', ['record' => $match->recordId]),
            StoredTexts::table($match->place) === 'treasury_accounts' => TreasuryAccountResource::getUrl('edit', ['record' => $match->recordId]),
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return (string) __('treasury::personal_data.removal.'.$key, $replace);
    }
}
