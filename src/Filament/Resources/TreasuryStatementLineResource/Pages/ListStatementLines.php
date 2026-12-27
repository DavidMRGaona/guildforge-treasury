<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\StatementCandidateDTO;
use Modules\Treasury\Application\DTOs\StatementStandingDTO;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Application\Services\StatementStandingsInterface;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Support\ForgetsStatement;
use Modules\Treasury\Filament\Support\ImportStatementAction;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\StatementBalanceAction;
use Modules\Treasury\Filament\Support\StatementTexts;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;

/**
 * The tray: the lines nobody has dealt with, and the others apart
 */
final class ListStatementLines extends ListRecords
{
    use ForgetsStatement;
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;
    use TellsWhenRowIsGone;

    /** Of the text of another line, told in a notice */
    private const int EXCERPT_LENGTH = 60;

    protected static string $resource = TreasuryStatementLineResource::class;

    /** @var list<TreasuryFiscalYearModel>|null read once per request */
    private ?array $years = null;

    /** @var array<string, list<StatementCandidateDTO>>|null by line, those of the page worked out once per request */
    private ?array $suggestions = null;

    /** @var array<string, list<StatementCandidateDTO>> by line, asked by several fields of its dialog */
    private array $offered = [];

    /** @var array<string, StatementStandingDTO|null> by account, asked by several figures of the dialog */
    private array $standings = [];

    public function getTitle(): string
    {
        return StatementTexts::text('title');
    }

    public function getSubheading(): string
    {
        return StatementTexts::text('subheading');
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'pending' => $this->tab('pending', static fn (Builder $query): Builder => (new TreasuryStatementLineModel)->scopePending($query))
                ->badge(static fn (): int => TreasuryStatementLineModel::query()->pending()->count()),
            'settled' => $this->tab('settled', static fn (Builder $query): Builder => (new TreasuryStatementLineModel)->scopeSettled($query)),
            'discarded' => $this->tab('discarded', static fn (Builder $query): Builder => $query->whereNotNull('discard_reason')),
            'all' => $this->tab('all', static fn (Builder $query): Builder => $query),
        ];
    }

    /**
     * What somebody has to know of a line before dealing with it
     *
     * @return list<string>
     */
    public function marksOf(TreasuryStatementLineModel $line): array
    {
        if ($line->isDiscarded()) {
            return [StatementTexts::text('marks.discarded', ['reason' => implode('. ', array_filter([StatementTexts::text('reasons.'.$line->discard_reason), $line->discard_note]))])];
        }

        return $line->isSettled() ? [] : array_values(array_filter([$this->yearMark($line), $this->doubtMark($line), $this->staleMark($line)]));
    }

    /**
     * What it goes with in the ledger, or what it may be
     */
    public function ledgerOf(TreasuryStatementLineModel $line): ?string
    {
        if ($line->isDiscarded()) {
            return null;
        }

        if ($line->isSettled()) {
            $entries = $line->matches->map(static fn (TreasuryStatementMatchModel $match): string => $match->entry->occurred_on->format('d/m/Y').' · '.$match->entry->concept);

            return StatementTexts::text('marks.settled', ['entries' => $entries->implode(' / ')]);
        }

        $suggested = $this->suggestedFor($line);

        return match (count($suggested)) {
            0 => null,
            1 => StatementTexts::text('marks.suggested', ['entry' => $suggested[0]->on->format('d/m/Y').' · '.$suggested[0]->concept]),
            default => StatementTexts::choice('marks.suggested_many', count($suggested)),
        };
    }

    /**
     * Whether the fiscal year of a line takes what is done with it
     */
    public function isOpen(TreasuryStatementLineModel $line): bool
    {
        return $this->yearMark($line) === null;
    }

    /**
     * @return list<StatementCandidateDTO>
     */
    public function suggestedFor(TreasuryStatementLineModel $line): array
    {
        $matches = app(StatementMatchServiceInterface::class);

        if ($this->suggestions === null) {
            $records = $this->getTableRecords();
            $shown = array_filter($records instanceof Collection ? $records->all() : $records->items(), static fn (mixed $record): bool => $record instanceof TreasuryStatementLineModel);
            $this->suggestions = $matches->suggestions(array_values(array_map(static fn (TreasuryStatementLineModel $record): string => $record->id, $shown)));
        }

        return $this->suggestions[$line->id] ??= $matches->suggestions([$line->id])[$line->id];
    }

    /**
     * @return list<StatementCandidateDTO>
     */
    public function offeredFor(TreasuryStatementLineModel $line): array
    {
        try {
            return $this->offered[$line->id] ??= app(StatementMatchServiceInterface::class)->offered($line->id);
        } catch (StatementNotFoundException) {
            // Its import was undone meanwhile, and the page says it
            return [];
        }
    }

    /**
     * Once a line is dealt with: the dialog may have asked for the lines and what they may be before
     * that, and the page would show them as they were
     */
    #[Unexposed]
    public function lookAgain(): void
    {
        $this->suggestions = null;
        $this->offered = [];
        $this->flushCachedTableRecords();
    }

    public function standingOf(string $accountId): ?StatementStandingDTO
    {
        return array_key_exists($accountId, $this->standings)
            ? $this->standings[$accountId]
            : $this->standings[$accountId] = app(StatementStandingsInterface::class)->of($accountId);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            ImportStatementAction::make(),
            StatementBalanceAction::make(),
            Action::make('imports')
                ->label(StatementTexts::text('imports.label'))
                ->icon('heroicon-o-inbox-stack')
                ->color('gray')
                ->url(TreasuryStatementLineResource::getUrl('imports')),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.statements')]),
        ];
    }

    protected function goneText(): string
    {
        return 'statements.gone';
    }

    private function doubtMark(TreasuryStatementLineModel $line): ?string
    {
        return match (true) {
            $line->repeats_line_id === null => null,
            $line->repeated?->text === null => StatementTexts::text('marks.doubtful'),
            default => StatementTexts::text('marks.doubtful_of', ['text' => Str::limit($line->repeated->text, self::EXCERPT_LENGTH, '…')]),
        };
    }

    /**
     * It went with some entries that say something else now, as a payment that changed
     */
    private function staleMark(TreasuryStatementLineModel $line): ?string
    {
        return $line->matches->isEmpty() ? null : StatementTexts::text('marks.stale');
    }

    private function yearMark(TreasuryStatementLineModel $line): ?string
    {
        $this->years ??= array_values(TreasuryFiscalYearModel::query()->get()->all());
        $day = $line->occurred_on->format('Y-m-d');
        $year = array_find($this->years, static fn (TreasuryFiscalYearModel $year): bool => $year->starts_on->format('Y-m-d') <= $day && $day <= $year->ends_on->format('Y-m-d'));

        return match ($year?->status) {
            FiscalYearStatus::Open->value => null,
            FiscalYearStatus::Closed->value => StatementTexts::text('marks.closed'),
            FiscalYearStatus::Approved->value => StatementTexts::text('marks.approved'),
            default => StatementTexts::text('marks.no_year'),
        };
    }

    /**
     * @param  \Closure(Builder<TreasuryStatementLineModel>): Builder<TreasuryStatementLineModel>  $which
     */
    private function tab(string $name, \Closure $which): Tab
    {
        // The dialog of a row stays open when somebody takes it to another tab meanwhile
        return Tab::make(StatementTexts::text('tabs.'.$name))->modifyQueryUsing($which)->excludeQueryWhenResolvingRecord();
    }
}
