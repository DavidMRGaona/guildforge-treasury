<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\Shortfalls;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

final class ListTreasuryEntries extends ListRecords
{
    protected static string $resource = TreasuryEntryResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('entries.title');
    }

    /**
     * What the ledger leaves below zero and cannot be, while it is so
     */
    public function getSubheading(): ?Htmlable
    {
        $shortfalls = Shortfalls::all();

        return $shortfalls === [] ? null : new HtmlString(implode('<br>', array_map(e(...), $shortfalls)));
    }

    /**
     * What the entries shown add up to, those of other pages of the list included. Transfers and
     * movements of equity are neither income nor expense, so they are left out.
     */
    public function totals(): string
    {
        $sums = $this->getFilteredTableQuery()?->clone()->toBase()
            ->whereIn('kind', [EntryKind::Income->value, EntryKind::Expense->value])
            ->reorder()
            ->groupBy('kind')
            ->select('kind')
            ->selectRaw('sum(effect_cents) as cents')
            ->pluck('cents', 'kind');
        $income = Money::fromCents((int) ($sums[EntryKind::Income->value] ?? 0));
        $expenses = Money::fromCents(-(int) ($sums[EntryKind::Expense->value] ?? 0));

        return TreasuryTexts::text('entries.totals', [
            'income' => TreasuryTexts::money($income),
            'expenses' => TreasuryTexts::money($expenses),
            'difference' => TreasuryTexts::money($income->minus($expenses)),
        ]);
    }

    /**
     * Filament closes the dialog of a row that is not there any more without a word
     */
    #[Unexposed]
    public function bootedInteractsWithTable(): void
    {
        $entryId = $this->mountedActions[0]['context']['recordKey'] ?? null;
        parent::bootedInteractsWithTable();

        if (is_string($entryId) && $this->mountedActions === [] && TreasuryEntryModel::query()->whereKey($entryId)->doesntExist()) {
            EntryActions::tell(TreasuryTexts::text('entries.gone'));
        }
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(TreasuryTexts::text('entries.create')), ChangeHistory::deletedEntries()];
    }
}
