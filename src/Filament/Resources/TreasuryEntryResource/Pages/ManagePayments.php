<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Application\DTOs\PaymentSourceDTO;
use Modules\Treasury\Application\Services\PayersInterface;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\PaymentActions;
use Modules\Treasury\Filament\Support\ShowsPayers;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;

/**
 * «Cobros automáticos»: where the payments of other modules come from, how they are, and those the
 * ledger does not say yet, with why. Seen with any treasury permission.
 */
final class ManagePayments extends Page implements HasTable
{
    use HasKnowledgeGuideAction;
    use InteractsWithTable {
        bootedInteractsWithTable as private bootTable;
    }
    use KeepsToAPageWithRows;
    use ShowsPayers;

    protected static string $resource = TreasuryEntryResource::class;

    /** @var list<PaymentSourceDTO>|null read once per request */
    private ?array $sources = null;

    public function getTitle(): string
    {
        return $this->text('title');
    }

    public function getSubheading(): string
    {
        return $this->text('subheading');
    }

    public function content(Schema $schema): Schema
    {
        $sources = array_map($this->section(...), $this->sources());

        return $schema->components([
            ...($sources === [] ? [TextEntry::make('none')->label($this->text('source.list'))->hiddenLabel()->state($this->text('source.none'))] : $sources),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(TreasuryPaymentModel::query()
                ->with('source')
                ->withCount('vouchers')
                // Also those that wait for nothing and keep vouchers, which nobody would see otherwise
                ->where(static fn (Builder $query): Builder => $query->where('state', PaymentState::Waiting->value)->orWhereHas('vouchers')))
            ->heading($this->text('table'))
            ->modelLabel($this->text('model.singular'))
            ->pluralModelLabel($this->text('model.plural'))
            // Followed while a pass brings them in
            ->poll(fn (): ?string => array_any($this->sources(), static fn (PaymentSourceDTO $source): bool => $source->isPassing) ? '5s' : null)
            ->columns([
                TextColumn::make('paid_on')
                    ->label($this->text('fields.paid_on'))
                    ->date('d/m/Y')
                    ->sortable()
                    ->visibleFrom('sm'),
                TextColumn::make('concept')
                    ->label($this->text('fields.concept'))
                    // Where the day and the reason have no room for a column of their own
                    ->description(fn (TreasuryPaymentModel $record): HtmlString => new HtmlString(
                        '<span class="sm:hidden">'.$record->paid_on?->format('d/m/Y').'</span>'
                        .'<span class="block">'.e($this->payerOf($record)?->title).'</span>'
                        .'<span class="block md:hidden">'.e($this->reason($record)).'</span>'
                        .'<span class="block">'.e($this->vouchersOf($record)).'</span>',
                    ))
                    ->wrap(),
                TextColumn::make('waits_for')
                    ->label($this->text('fields.waits_for'))
                    ->state($this->reason(...))
                    ->description($this->help(...))
                    ->wrap()
                    ->visibleFrom('md'),
                TextColumn::make('source')
                    ->label($this->text('fields.source'))
                    ->state(static fn (TreasuryPaymentModel $record): ?string => $record->source?->label)
                    ->wrap()
                    ->visibleFrom('2xl'),
                TextColumn::make('amount')
                    ->label($this->text('fields.amount'))
                    ->state(static fn (TreasuryPaymentModel $record): string => TreasuryTexts::money(Money::fromCents((int) ($record->waiting_cents ?? $record->amount_cents))))
                    ->alignment(Alignment::End),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    PaymentActions::vouchers(),
                    PaymentActions::annul(),
                    PaymentActions::deleteVouchers(),
                ]),
            ])
            ->emptyStateHeading($this->text('empty.heading'))
            ->emptyStateDescription($this->text('empty.description'))
            ->defaultSort('paid_on');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        $isActive = fn (string $type): bool => $this->source($type)?->isActive === true;

        return [
            // Not taken away with its dialog open when somebody else has just done it: the service says so
            ...array_map(fn (PaymentSourceDTO $source): Action => PaymentActions::activate($source)
                ->visible(fn (): bool => ! $isActive($source->type) || ($this->mountedActions[0]['name'] ?? null) === PaymentActions::activationOf($source->type)), $this->sources()),
            PaymentActions::refresh()
                ->visible(fn (): bool => array_any($this->sources(), static fn (PaymentSourceDTO $source): bool => $source->isActive)),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.payments')]),
        ];
    }

    /**
     * As TellsWhenRowIsGone, for a page whose table is its own: one entered meanwhile takes its
     * dialog with it, and this says it
     */
    #[Unexposed]
    public function bootedInteractsWithTable(): void
    {
        $id = $this->mountedActions[0]['context']['recordKey'] ?? null;
        $this->bootTable();

        if (is_string($id) && $this->mountedActions === [] && $this->getTable()->getQuery()?->clone()->whereKey($id)->doesntExist() === true) {
            EntryActions::tell($this->text('gone'));
        }
    }

    /**
     * Read again after an action has changed them
     */
    public function rendering(): void
    {
        $this->sources = null;
    }

    /**
     * Told as it is when shown, so what an action has just done is seen
     */
    private function section(PaymentSourceDTO $source): Section
    {
        $name = 'source_'.md5($source->type);
        $now = fn (): PaymentSourceDTO => $this->source($source->type) ?? $source;

        return Section::make($source->label)
            ->schema([
                TextEntry::make($name)
                    ->label($this->text('source.state'))
                    ->hiddenLabel()
                    ->state(fn (): string => $this->stateOf($now())),
                TextEntry::make($name.'_rejected')
                    ->label($this->text('source.rejected_label'))
                    ->hiddenLabel()
                    ->visible(static fn (): bool => $now()->rejectedCount > 0)
                    ->color('danger')
                    ->listWithLineBreaks()
                    ->state(fn (): array => [PaymentActions::choice('source.rejected', $now()->rejectedCount), ...$this->rejected($now())]),
            ]);
    }

    private function stateOf(PaymentSourceDTO $source): string
    {
        $when = $source->passedAt instanceof \DateTimeImmutable ? app(TimezoneServiceInterface::class)->format($source->passedAt) : '';

        return $this->text('source.'.match (true) {
            ! $source->isActive => 'inactive',
            ! $source->isOffered => 'missing',
            $source->isPassing => 'passing',
            ! $source->passedAt instanceof \DateTimeImmutable => 'never',
            $source->outcome === PaymentReadOutcome::Read => 'read',
            default => 'failed',
        }, ['when' => $when]);
    }

    /**
     * Those that could not be read, as their source shows them to whoever looks
     *
     * @return list<string>
     */
    private function rejected(PaymentSourceDTO $source): array
    {
        $payments = [];

        foreach ($source->rejectedIds as $id) {
            $payments['id_'.$id] = ['type' => $source->type, 'id' => $id];
        }

        return array_values(array_map(static fn (PaymentDescriptionDTO $payer): string => $payer->title, app(PayersInterface::class)->of($payments, auth()->user())));
    }

    private function reason(TreasuryPaymentModel $payment): string
    {
        $reason = WaitReason::tryFrom((string) $payment->waits_for);

        return implode(' · ', array_filter([
            $reason instanceof WaitReason ? $this->text('waits.'.$reason->value) : null,
            $payment->state === PaymentState::BeforeStart->value ? $this->text('waits.before_start') : null,
            $payment->unavailable_since === null ? null : $this->text('review.notice'),
        ]));
    }

    /**
     * What happens to it next, and what the ledger says meanwhile when it says it already
     */
    private function help(TreasuryPaymentModel $payment): string
    {
        return $payment->waiting_cents === null || $payment->waiting_cents === $payment->amount_cents
            ? $this->text('waits_help.'.($payment->waits_for ?? $payment->state))
            : $this->text('waits_help.change_of_amount', ['amount' => TreasuryTexts::money(Money::fromCents((int) $payment->amount_cents))]);
    }

    private function vouchersOf(TreasuryPaymentModel $payment): string
    {
        $count = (int) $payment->getAttribute('vouchers_count');

        return $count === 0 ? '' : PaymentActions::choice('vouchers.kept', $count);
    }

    private function source(string $type): ?PaymentSourceDTO
    {
        return array_find($this->sources(), static fn (PaymentSourceDTO $source): bool => $source->type === $type);
    }

    /**
     * @return list<PaymentSourceDTO>
     */
    private function sources(): array
    {
        return $this->sources ??= app(PaymentSourcesInterface::class)->all();
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('payments.'.$key, $replace);
    }
}
