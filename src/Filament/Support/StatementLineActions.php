<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;

/**
 * What is done with the lines of the statements, with one or with those ticked
 */
final class StatementLineActions
{
    public const string DISCARD = 'discard';

    public const string RECOVER = 'recover';

    public const string DISCARD_MANY = 'discardMany';

    public const string RECOVER_MANY = 'recoverMany';

    public static function discard(): Action
    {
        return self::discarding(Action::make(self::DISCARD))
            ->authorize('update')
            // Not taken away with its dialog open when somebody else has just done it: it says so
            ->visible(static fn (object $livewire, TreasuryStatementLineModel $record): bool => (! $record->isDiscarded() && ! $record->isSettled()) || OpenDialog::isOf($livewire, self::DISCARD, $record))
            ->action(static function (Action $action, TreasuryStatementLineModel $record, array $data): void {
                self::discardAll($action, [$record->id], $data);
            });
    }

    public static function discardMany(): BulkAction
    {
        return self::discarding(BulkAction::make(self::DISCARD_MANY))
            ->authorize(self::isAllowed(...))
            ->action(static function (BulkAction $action, Collection $records, array $data): void {
                self::discardAll($action, self::ids($records), $data);
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function recover(): Action
    {
        return self::recovering(Action::make(self::RECOVER))
            ->authorize('update')
            ->visible(static fn (TreasuryStatementLineModel $record): bool => $record->isDiscarded())
            ->action(static function (TreasuryStatementLineModel $record): void {
                self::recoverAll([$record->id]);
            });
    }

    public static function recoverMany(): BulkAction
    {
        return self::recovering(BulkAction::make(self::RECOVER_MANY))
            ->authorize(self::isAllowed(...))
            ->action(static function (Collection $records): void {
                self::recoverAll(self::ids($records));
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @return TAction
     */
    private static function discarding(Action $action): Action
    {
        return $action
            ->label(self::text('discard.label'))
            ->icon('heroicon-o-archive-box-x-mark')
            ->color('gray')
            ->modalHeading(self::text('discard.heading'))
            ->modalDescription(self::text('discard.description'))
            ->modalSubmitActionLabel(self::text('discard.label'))
            ->schema([
                Select::make('reason')
                    ->label(self::text('discard.reason'))
                    ->options(TreasuryTexts::options('statements.reasons', DiscardReason::cases()))
                    ->native(false)
                    ->live()
                    ->required(),
                TextInput::make('note')
                    ->label(self::text('discard.note'))
                    ->helperText(self::text('discard.note_help'))
                    ->maxLength(StatementLine::NOTE_MAX_LENGTH)
                    ->required(static fn (Get $get): bool => $get('reason') === DiscardReason::Other->value),
            ]);
    }

    /**
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @return TAction
     */
    private static function recovering(Action $action): Action
    {
        return $action
            ->label(self::text('recover.label'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray');
    }

    /**
     * @param  list<string>  $ids
     * @param  array<array-key, mixed>  $data
     */
    private static function discardAll(Action $action, array $ids, array $data): void
    {
        $reason = DiscardReason::tryFrom(is_string($data['reason'] ?? null) ? $data['reason'] : '');

        try {
            $done = $reason instanceof DiscardReason
                ? app(StatementLineServiceInterface::class)->discard($ids, $reason, is_string($data['note'] ?? null) ? $data['note'] : null, EntryActions::actor())
                : throw new InvalidArgumentException('A line is discarded saying why');
            self::told('discard.done', $done);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; a note of odd spaces slips past them
            EntryActions::tell(self::text('refusals.note_needed'));
            $action->halt();
        }
    }

    /**
     * @param  list<string>  $ids
     */
    private static function recoverAll(array $ids): void
    {
        self::told('recover.done', app(StatementLineServiceInterface::class)->recover($ids));
    }

    private static function told(string $key, int $count): void
    {
        $notice = Notification::make()->title(StatementTexts::choice($key, $count));
        ($count === 0 ? $notice->warning() : $notice->success())->send();
    }

    /**
     * @param  Collection<int, TreasuryStatementLineModel>  $records
     * @return list<string>
     */
    private static function ids(Collection $records): array
    {
        return array_values($records->map(static fn (TreasuryStatementLineModel $line): string => $line->id)->all());
    }

    private static function isAllowed(): bool
    {
        return Gate::allows('viewAny', TreasuryStatementLineModel::class);
    }

    private static function text(string $key): string
    {
        return StatementTexts::text($key);
    }
}
