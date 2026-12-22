<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Impersonation\ReadOnlyActions;
use Closure;
use Filament\Actions\Action;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * How the history reads in the panel: newest first, each change with who made it, when, and what
 * every field said before and after. It shows what was recorded, names as they were then; who made
 * it is read when shown.
 */
final class ChangeHistory
{
    public const string OPENING = 'openingHistory';

    public const string ENTRY = 'entryHistory';

    public const string DELETED_ENTRIES = 'deletedEntries';

    /** Deletions shown at once */
    private const int DELETED_SHOWN = 200;

    /** Longer texts are cut in the history */
    private const int TEXT_LIMIT = 120;

    /**
     * «Historial de la apertura», of every first year there has been: one deleted leaves its trace
     */
    public static function opening(): Action
    {
        return self::action(self::OPENING, self::text('opening'), static fn (Builder $query): Builder => $query->where('subject_type', ChangeSubject::Opening->value));
    }

    /**
     * «Historial» of an entry, its vouchers included
     */
    public static function entry(): Action
    {
        return self::action(self::ENTRY, self::text('entry'), static fn (Builder $query, ?Model $record): Builder => $query
            ->where('subject_type', ChangeSubject::Entry->value)
            ->where('subject_id', (string) $record?->getKey()));
    }

    /**
     * «Entradas borradas»: the last ones, with all they said, who deleted them and when
     */
    public static function deletedEntries(): Action
    {
        return self::action(self::DELETED_ENTRIES, self::text('deleted_entries'), static fn (Builder $query): Builder => $query
            ->where('subject_type', ChangeSubject::Entry->value)
            ->where('action', ChangeAction::Deleted->value)
            ->limit(self::DELETED_SHOWN))
            ->modalDescription(self::text('deleted_entries_description', ['count' => (string) self::DELETED_SHOWN]));
    }

    /**
     * @param  Closure(Builder<TreasuryChangeModel>, Model|null): Builder<TreasuryChangeModel>  $which  given the record it is of, if any
     */
    private static function action(string $name, string $label, Closure $which): Action
    {
        return ReadOnlyActions::allow(Action::make($name)
            ->label($label)
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->authorize(static fn (): bool => Gate::allows('viewAny', TreasuryFiscalYearModel::class))
            // An entry always has one, so its row asks nothing
            ->visible(static fn (?Model $record): bool => $name === self::ENTRY || $which(TreasuryChangeModel::query(), $record)->exists())
            ->slideOver()
            ->modalHeading($label)
            ->modalContent(static function (?Model $record) use ($which): View {
                /** @var view-string $view */
                $view = 'treasury::filament.change-history';

                return view($view, ['entries' => self::entries($which(TreasuryChangeModel::query(), $record))]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(self::text('close')));
    }

    /**
     * @param  Builder<TreasuryChangeModel>  $changes
     * @return list<array{title: string, lines: list<string>, by: string}>
     */
    private static function entries(Builder $changes): array
    {
        $timezones = app(TimezoneServiceInterface::class);

        return array_values($changes
            ->with('actor')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (TreasuryChangeModel $change): array => [
                'title' => self::text('actions.'.$change->subject_type.'.'.$change->action),
                'lines' => array_map(self::line(...), $change->changes),
                'by' => self::text('by', [
                    'who' => TreasuryTexts::person($change->actor),
                    'when' => $change->created_at === null ? '' : $timezones->format($change->created_at),
                ]),
            ])
            ->all());
    }

    /**
     * «Saldo inicial de Banco: 100,00 € → 250,00 €»
     *
     * @param  array{field: string, name: string|null, from: string|null, to: string|null}  $change
     */
    private static function line(array $change): string
    {
        return self::text('change', [
            'field' => self::text('fields.'.$change['field'], ['name' => $change['name'] ?? '']),
            'from' => self::value($change['field'], $change['from']),
            'to' => self::value($change['field'], $change['to']),
        ]);
    }

    /**
     * A stored value as people read it
     */
    private static function value(string $field, ?string $value): string
    {
        if ($value === null) {
            return self::text('nothing');
        }

        return match ($field) {
            'balance', 'equity_amount', 'pending_amount', 'amount' => TreasuryTexts::money(Money::fromCents((int) $value)),
            'equity_kind' => TreasuryTexts::text('categories.equity_kinds.'.$value),
            'pending_direction' => TreasuryTexts::text('opening.directions.'.$value),
            'kind' => TreasuryTexts::text('entries.kinds.'.$value),
            'movement' => TreasuryTexts::text('entries.movements.'.$value),
            'occurred_on', 'voucher_issued_on' => implode('/', array_reverse(explode('-', $value))),
            default => Str::limit($value, self::TEXT_LIMIT),
        };
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('history.'.$key, $replace);
    }
}
