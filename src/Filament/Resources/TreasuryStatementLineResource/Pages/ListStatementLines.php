<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Support\ForgetsStatement;
use Modules\Treasury\Filament\Support\ImportStatementAction;
use Modules\Treasury\Filament\Support\StatementTexts;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;

/**
 * The tray: the lines nobody has dealt with, and the others apart
 */
final class ListStatementLines extends ListRecords
{
    use ForgetsStatement;
    use TellsWhenRowIsGone;

    /** Of the text of another line, told in a notice */
    private const int EXCERPT_LENGTH = 60;

    protected static string $resource = TreasuryStatementLineResource::class;

    /** @var list<TreasuryFiscalYearModel>|null read once per request */
    private ?array $years = null;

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
            'pending' => $this->tab('pending', static fn (Builder $query): Builder => $query->whereNull('discard_reason'))
                ->badge(static fn (): int => TreasuryStatementLineModel::query()->pending()->count()),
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

        return array_values(array_filter([$this->yearMark($line), $this->doubtMark($line)]));
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            ImportStatementAction::make(),
            Action::make('imports')
                ->label(StatementTexts::text('imports.label'))
                ->icon('heroicon-o-inbox-stack')
                ->color('gray')
                ->url(TreasuryStatementLineResource::getUrl('imports')),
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
