<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Application\DTOs\AccountChecksDTO;
use Modules\Treasury\Application\DTOs\BalanceCheckStandingDTO;
use Modules\Treasury\Application\Services\BalanceCheckStandingsInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Support\BalanceCheckActions;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;

/**
 * «Comprobaciones de saldo» of one account: seen with any treasury permission. Every difference is
 * against the ledger as it is now; what it was when checked is told beside it when it is another.
 *
 * @extends ManageRelatedRecords<TreasuryAccountModel>
 */
final class ManageBalanceChecks extends ManageRelatedRecords
{
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;
    use TellsWhenGone;
    use TellsWhenRowIsGone;

    protected static string $resource = TreasuryAccountResource::class;

    protected static string $relationship = 'balanceChecks';

    /** @var array<string, BalanceCheckStandingDTO>|null worked out once per request */
    private ?array $standings = null;

    public function getTitle(): string
    {
        return $this->text('title', ['name' => $this->getRecord()->name]);
    }

    public function getBreadcrumb(): string
    {
        return $this->text('navigation');
    }

    /**
     * The last day it squared, which is what a new treasurer and the closing look at
     */
    public function getSubheading(): string
    {
        $summary = app(BalanceCheckStandingsInterface::class)->summaryOf($this->getRecord()->id);

        return match (true) {
            ! $summary instanceof AccountChecksDTO => $this->text('summary.never'),
            ! $summary->squaredOn instanceof \DateTimeImmutable => $this->text('summary.none'),
            default => $this->text('summary.squared', ['day' => $summary->squaredOn->format('d/m/Y')]),
        };
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel($this->text('model.singular'))
            ->pluralModelLabel($this->text('model.plural'))
            ->columns([
                TextColumn::make('checked_on')
                    ->label($this->text('fields.checked_on'))
                    ->date('d/m/Y')
                    ->visibleFrom('sm'),

                TextColumn::make('real')
                    ->label($this->text('fields.real'))
                    ->state(static fn (TreasuryBalanceCheckModel $record): string => TreasuryTexts::money(Money::fromCents($record->real_cents)))
                    // On phones the day goes here: its column would push the actions out
                    ->description(static fn (TreasuryBalanceCheckModel $record): HtmlString => new HtmlString('<span class="sm:hidden">'.$record->checked_on->format('d/m/Y').'</span>'))
                    ->alignment(Alignment::End),

                TextColumn::make('book')
                    ->label($this->text('fields.book'))
                    ->state(fn (TreasuryBalanceCheckModel $record): string => TreasuryTexts::money($this->standingOf($record)->book))
                    ->alignment(Alignment::End)
                    ->visibleFrom('md'),

                TextColumn::make('difference')
                    ->label($this->text('fields.difference'))
                    ->state(fn (TreasuryBalanceCheckModel $record): string => $this->shortly($this->standingOf($record)->difference))
                    ->color(fn (TreasuryBalanceCheckModel $record): string => match (true) {
                        ! $this->standingOf($record)->counts => 'gray',
                        $this->standingOf($record)->difference->cents === 0 => 'success',
                        default => 'warning',
                    })
                    ->description($this->aside(...))
                    ->wrap()
                    ->alignment(Alignment::End),

                TextColumn::make('checked_by')
                    ->label($this->text('fields.checked_by'))
                    ->state(static fn (TreasuryBalanceCheckModel $record): string => TreasuryTexts::person($record->checker))
                    ->wrap()
                    ->visibleFrom('xl'),

                TextColumn::make('note')
                    ->label($this->text('fields.note'))
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('2xl'),

                TextColumn::make('created_at')
                    ->label($this->text('fields.created_at'))
                    ->dateTime('d/m/Y H:i')
                    ->visibleFrom('2xl'),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('checker'))
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    BalanceCheckActions::entries(),
                    BalanceCheckActions::delete(),
                ]),
            ])
            ->emptyStateHeading($this->text('empty.heading'))
            ->emptyStateDescription($this->text('empty.description'))
            // Those of the same day by when they were made, which their ids follow
            ->defaultSort(static fn (Builder $query): Builder => $query->orderByDesc('checked_on')->orderByDesc('id'));
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [BalanceCheckActions::check(), ChangeHistory::deletedBalanceChecks(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.statements') ?? $this->knowledgeGuideAction('treasury.panel.treasury')])];
    }

    protected function goneText(): string
    {
        return 'accounts.gone';
    }

    protected function rowGoneText(): string
    {
        return 'checks.gone';
    }

    private function standingOf(TreasuryBalanceCheckModel $check): BalanceCheckStandingDTO
    {
        if (! isset($this->standings[$check->id])) {
            $this->standings = app(BalanceCheckStandingsInterface::class)->ofAccount($check->account_id);
        }

        return $this->standings[$check->id];
    }

    /**
     * What is not seen in the difference: that it was another when checked, or that a later check
     * of the day is the one that counts
     */
    private function aside(TreasuryBalanceCheckModel $check): ?string
    {
        $standing = $this->standingOf($check);
        $then = Money::fromCents($check->real_cents - $check->book_cents);

        $asides = array_filter([
            $then->cents === $standing->difference->cents ? null : $this->text('then', ['difference' => mb_lcfirst($this->shortly($then))]),
            $standing->counts ? null : $this->text('superseded'),
        ]);

        return $asides === [] ? null : implode(' · ', $asides);
    }

    private function shortly(Money $difference): string
    {
        return $difference->cents === 0 ? $this->text('differences.none') : TreasuryTexts::signedMoney($difference);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('checks.'.$key, $replace);
    }
}
