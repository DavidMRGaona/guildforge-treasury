<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\ExportAction;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\LedgerExport;
use Modules\Treasury\Filament\Support\PaymentActions;
use Modules\Treasury\Filament\Support\Shortfalls;
use Modules\Treasury\Filament\Support\ShowsPayers;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;

final class ListTreasuryEntries extends ListRecords
{
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;
    use ShowsPayers;
    use TellsWhenRowIsGone;

    protected static string $resource = TreasuryEntryResource::class;

    /** The account of those to be classified, read once per request; blank without one */
    private ?string $unclassified = null;

    public function getTitle(): string
    {
        return TreasuryTexts::text('entries.title');
    }

    /**
     * What somebody has to look at: what the ledger leaves below zero and cannot be, and what comes
     * from other modules and is not entered, waits to change or its source lost
     */
    public function getSubheading(): ?Htmlable
    {
        $toReview = TreasuryEntryResource::sourceUnavailable(TreasuryEntryModel::query())->count();
        $waiting = TreasuryPaymentModel::query()->where('state', PaymentState::Waiting->value);
        $toChange = $waiting->clone()->whereIn('waits_for', array_column(WaitReason::ofAChange(), 'value'))->count();
        $notEntered = $waiting->count() - $toChange;
        $lines = array_map(e(...), Shortfalls::all());

        if ($toReview > 0) {
            $lines[] = $this->linked(trans_choice('treasury::messages.entries.to_review', $toReview), TreasuryEntryResource::urlOfUnavailable());
        }

        foreach (['not_entered' => $notEntered, 'not_changed' => $toChange] as $what => $count) {
            if ($count > 0) {
                $lines[] = $this->linked(trans_choice('treasury::messages.entries.'.$what, $count), TreasuryEntryResource::getUrl('payments'));
            }
        }

        return $lines === [] ? null : new HtmlString(implode('<br>', $lines));
    }

    /**
     * What somebody has to look at of an automatic entry: which account it goes to, and whether it was paid
     *
     * @return list<string>
     */
    public function marksOf(TreasuryEntryModel $entry): array
    {
        if ($entry->payment_id === null) {
            return [];
        }

        $this->unclassified ??= app(TreasurySettingsInterface::class)->current()->unclassifiedAccountId ?? '';

        return array_values(array_filter([
            $entry->account_id === $this->unclassified && $entry->reverses_entry_id === null ? TreasuryTexts::text('entries.filters.notices.unclassified') : null,
            PaymentActions::isToReview($entry) ? TreasuryTexts::text('entries.filters.notices.source_unavailable') : null,
        ]));
    }

    private function linked(string $text, string $url): string
    {
        return '<a href="'.e($url).'" style="text-decoration: underline">'.e($text).'</a>';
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

        $shown = $entries->clone()->reorder()->select('treasury_entries.id');
        $collected = (int) TreasuryEntryModel::collectedOfGrants()->where('pendings.grant_id', $grantId)->whereIn('entries.id', $shown->clone())->sum('entries.effect_cents');
        $cents = TreasuryGrantShareModel::query()
            ->where('grant_id', $grantId)
            ->whereIn('entry_id', $shown)
            ->groupBy('kind')
            ->selectRaw('kind, sum(counted_cents) as cents')
            ->toBase()
            ->pluck('cents', 'kind');
        $of = static fn (GrantShareKind $kind): string => TreasuryTexts::money(Money::fromCents((int) ($cents[$kind->value] ?? 0)));

        return TreasuryTexts::text('entries.grant_totals', [
            'received' => TreasuryTexts::money(Money::fromCents((int) ($cents[GrantShareKind::Received->value] ?? 0) + $collected)),
            'spent' => $of(GrantShareKind::Spent),
            'repaid' => $of(GrantShareKind::Repaid),
        ]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(TreasuryTexts::text('entries.create')),
            $this->payments(),
            ExportAction::make(
                'ledger',
                TreasuryEntryModel::class,
                fn (): array => LedgerExport::ofList($this)->sheets(),
                LedgerExport::fileName(...),
                LedgerExport::title(...),
            ),
            ChangeHistory::deletedEntries(),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.ledger')]),
        ];
    }

    private function payments(): Action
    {
        return Action::make('payments')
            ->label(TreasuryTexts::text('payments.open'))
            ->icon('heroicon-o-arrow-down-on-square-stack')
            ->color('gray')
            ->url(TreasuryEntryResource::getUrl('payments'))
            // Nothing to see while no module offers any
            ->visible(static fn (): bool => app(PaymentSourcesInterface::class)->all() !== []);
    }

    protected function goneText(): string
    {
        return 'entries.gone';
    }
}
