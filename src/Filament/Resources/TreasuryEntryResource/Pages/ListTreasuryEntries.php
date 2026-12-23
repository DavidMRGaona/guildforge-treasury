<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\Shortfalls;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;

final class ListTreasuryEntries extends ListRecords
{
    use TellsWhenRowIsGone;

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

        return trim(TreasuryTexts::text('entries.totals', [
            'income' => TreasuryTexts::money($income),
            'expenses' => TreasuryTexts::money($expenses),
            'difference' => TreasuryTexts::money($income->minus($expenses)),
        ]).' '.$this->sharedToTheGrant());
    }

    /**
     * Filtered by a grant, what of those entries is of it: an entry may be only in part
     */
    private function sharedToTheGrant(): string
    {
        $grantId = $this->getTableFilterState('grant')['value'] ?? null;
        $entries = $this->getFilteredTableQuery();

        if (! is_string($grantId) || $grantId === '' || ! $entries instanceof Builder) {
            return '';
        }

        $cents = TreasuryGrantShareModel::query()
            ->where('grant_id', $grantId)
            ->whereIn('entry_id', $entries->clone()->reorder()->select('treasury_entries.id'))
            ->groupBy('kind')
            ->selectRaw('kind, sum(counted_cents) as cents')
            ->toBase()
            ->pluck('cents', 'kind');
        $of = static fn (GrantShareKind $kind): string => TreasuryTexts::money(Money::fromCents((int) ($cents[$kind->value] ?? 0)));

        return TreasuryTexts::text('entries.grant_totals', [
            'received' => $of(GrantShareKind::Received),
            'spent' => $of(GrantShareKind::Spent),
            'repaid' => $of(GrantShareKind::Repaid),
        ]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(TreasuryTexts::text('entries.create')), ChangeHistory::deletedEntries()];
    }

    protected function goneText(): string
    {
        return 'entries.gone';
    }
}
