<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use DateTimeImmutable;
use Filament\Actions\Action;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;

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

    public const string ACTIVITY = 'activityHistory';

    public const string BUDGET = 'budgetHistory';

    public const string GRANT = 'grantHistory';

    public const string PENDING = 'pendingHistory';

    public const string CLOSING = 'closingHistory';

    public const string DELETED_PENDINGS = 'deletedPendings';

    public const string DELETED_GRANTS = 'deletedGrants';

    public const string DELETED_ACTIVITIES = 'deletedActivities';

    public const string DELETED_BALANCE_CHECKS = 'deletedBalanceChecks';

    public const string STATEMENTS = 'statementsHistory';

    /** The field that holds an account of the site, whose name is read when shown */
    private const string PERSON = 'checked_by';

    /** What stands for the data RecordRetention took out of a change */
    private const string FORGOTTEN = 'forgotten';

    /** What the payments of other modules and the statements of the bank write by themselves */
    private const array AUTOMATIC = [ChangeAction::Entered->value, ChangeAction::Followed->value, ChangeAction::ChangeWaits->value, ChangeAction::Annulled->value, ChangeAction::TakenOut->value, ChangeAction::SourceLost->value, ChangeAction::MatchedAlone->value];

    /** Deletions shown at once */
    private const int DELETED_SHOWN = 200;

    /** Longer texts are folded in the history, and told whole when unfolded */
    private const int TEXT_LIMIT = 120;

    /** What a folded text shows before the part that changed */
    private const int BEFORE_THE_CHANGE = 25;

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
        return self::ofRecord(self::ENTRY, ChangeSubject::Entry);
    }

    /**
     * «Historial» of an activity
     */
    public static function activity(): Action
    {
        return self::ofRecord(self::ACTIVITY, ChangeSubject::Activity);
    }

    /**
     * «Historial» of a grant; what is shared to it is told in the one of each entry
     */
    public static function grant(): Action
    {
        return self::ofRecord(self::GRANT, ChangeSubject::Grant);
    }

    /**
     * «Historial» of something a year leaves pending, what was given up of it included
     */
    public static function pending(): Action
    {
        return self::ofRecord(self::PENDING, ChangeSubject::Pending);
    }

    /**
     * «Historial» of the closing of a fiscal year: its report, and each time it was closed, reopened or approved
     */
    public static function closing(): Action
    {
        return self::action(self::CLOSING, self::text('entry'), static fn (Builder $query, ?Model $record): Builder => $query
            ->where('subject_type', ChangeSubject::FiscalYear->value)
            ->where('subject_id', (string) $record?->getKey()));
    }

    public static function deletedPendings(): Action
    {
        return self::deleted(self::DELETED_PENDINGS, 'deleted_pendings', ChangeSubject::Pending);
    }

    /**
     * «Subvenciones borradas»: those added by mistake, since one with money shared to it is not deleted
     */
    public static function deletedGrants(): Action
    {
        return self::deleted(self::DELETED_GRANTS, 'deleted_grants', ChangeSubject::Grant);
    }

    /**
     * «Entradas borradas»: the last ones, with all they said, who deleted them and when
     */
    public static function deletedEntries(): Action
    {
        return self::deleted(self::DELETED_ENTRIES, 'deleted_entries', ChangeSubject::Entry, [ChangeAction::Deleted, ChangeAction::Annulled, ChangeAction::AnnulledByHand, ChangeAction::TakenOut, ChangeAction::VouchersDeleted]);
    }

    /**
     * «Historial del presupuesto» of a fiscal year or of an activity: every version, and the drafts deleted
     */
    public static function budget(): Action
    {
        return self::action(self::BUDGET, self::text('budget'), static fn (Builder $query, ?Model $record): Builder => $query
            ->where('subject_type', ChangeSubject::Budget->value)
            ->where('subject_id', (string) $record?->getKey()));
    }

    /**
     * «Actividades borradas»: those added by mistake, since one that has been used is archived
     */
    public static function deletedActivities(): Action
    {
        return self::deleted(self::DELETED_ACTIVITIES, 'deleted_activities', ChangeSubject::Activity);
    }

    private static function ofRecord(string $name, ChangeSubject $subject): Action
    {
        return self::action($name, self::text('entry'), static fn (Builder $query, ?Model $record): Builder => $query
            ->where('subject_type', $subject->value)
            ->where('subject_id', (string) $record?->getKey()))
            // There is always something to tell, so its row asks nothing
            ->visible();
    }

    /**
     * @param  list<ChangeAction>  $actions  what takes one away
     */
    private static function deleted(string $name, string $label, ChangeSubject $subject, array $actions = [ChangeAction::Deleted]): Action
    {
        return self::action($name, self::text($label), static fn (Builder $query): Builder => $query
            ->where('subject_type', $subject->value)
            ->whereIn('action', $actions)
            ->limit(self::DELETED_SHOWN))
            ->modalDescription(self::text('deleted_description', ['count' => (string) self::DELETED_SHOWN]));
    }

    /**
     * «Comprobaciones borradas»: the last ones, with all they said, who made and who deleted them.
     * Of an account, or of every one when there is no record: also of those deleted since
     */
    public static function deletedBalanceChecks(): Action
    {
        return self::action(self::DELETED_BALANCE_CHECKS, self::text('deleted_checks'), static fn (Builder $query, ?Model $record): Builder => $query
            ->where('subject_type', ChangeSubject::BalanceCheck->value)
            ->when($record instanceof Model, static fn (Builder $query): Builder => $query->where('subject_id', (string) $record?->getKey()))
            ->limit(self::DELETED_SHOWN))
            ->modalDescription(self::text('deleted_description', ['count' => (string) self::DELETED_SHOWN]));
    }

    /**
     * «Historial de extractos»: the last imports made and undone, for whoever sees the statements
     */
    public static function statements(): Action
    {
        return self::action(self::STATEMENTS, self::text('statements'), static fn (Builder $query): Builder => $query
            ->where('subject_type', ChangeSubject::Statement->value)
            ->limit(self::DELETED_SHOWN))
            ->authorize(static fn (): bool => Gate::allows('viewAny', TreasuryStatementImportModel::class))
            ->modalDescription(self::text('deleted_description', ['count' => (string) self::DELETED_SHOWN]));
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
            ->visible(static fn (?Model $record): bool => $which(TreasuryChangeModel::query(), $record)->exists())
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
     * @return list<array{title: string, lines: list<array{text: string, whole: array{from: string, to: string}|null}>, by: string}>
     */
    private static function entries(Builder $changes): array
    {
        $timezones = app(TimezoneServiceInterface::class);

        $changes = $changes->with('actor')->orderByDesc('created_at')->orderByDesc('id')->get();
        $people = self::people($changes);

        return array_values($changes
            ->map(static fn (TreasuryChangeModel $change): array => [
                'title' => self::title($change),
                'lines' => array_map(static fn (array $line): array => self::line($line, $people), $change->changes),
                'by' => self::text('by', [
                    'who' => $change->actor === null && in_array($change->action, self::AUTOMATIC, true) ? self::text('automatic') : TreasuryTexts::person($change->actor),
                    'when' => $change->created_at === null ? '' : $timezones->format($change->created_at),
                ]),
            ])
            ->all());
    }

    /**
     * The accounts the changes name in their fields, deactivated ones included, read at once
     *
     * @param  Collection<int, TreasuryChangeModel>  $changes
     * @return array<string, UserModel>
     */
    private static function people(Collection $changes): array
    {
        $ids = $changes
            ->flatMap(static fn (TreasuryChangeModel $change): array => array_filter($change->changes, static fn (array $field): bool => $field['field'] === self::PERSON))
            ->flatMap(static fn (array $field): array => array_filter([$field['from'], $field['to']]))
            ->unique()
            ->all();

        return $ids === [] ? [] : UserModel::query()->withTrashed()->whereKey($ids)->get()->keyBy('id')->all();
    }

    private static function title(TreasuryChangeModel $change): string
    {
        $isReversalDeleted = $change->action === ChangeAction::Deleted->value && in_array('reverses_concept', array_column($change->changes, 'field'), true);

        return self::text('actions.'.$change->subject_type.'.'.($isReversalDeleted ? 'reversal_deleted' : $change->action));
    }

    /**
     * «Saldo inicial de Banco: 100,00 € → 250,00 €», with both texts whole beside it when any is cut
     *
     * @param  array{field: string, name: string|null, from: string|null, to: string|null}  $change
     * @param  array<string, UserModel>  $people
     * @return array{text: string, whole: array{from: string, to: string}|null}
     */
    private static function line(array $change, array $people): array
    {
        // What went at the end of its period says so, and nothing it was nor became
        if ($change['field'] === self::FORGOTTEN) {
            return ['text' => self::text('fields.'.self::FORGOTTEN), 'whole' => null];
        }

        $from = self::value($change['field'], $change['from'], $people);
        $to = self::value($change['field'], $change['to'], $people);
        $start = self::whereTheyDiffer($from, $to);
        $excerpts = ['from' => self::excerpt($from, $start), 'to' => self::excerpt($to, $start)];
        $whole = ['from' => $from, 'to' => $to];

        return [
            'text' => self::text('change', [
                'field' => self::text('fields.'.$change['field'], ['name' => $change['name'] ?? '']),
                ...$excerpts,
            ]),
            'whole' => $excerpts === $whole ? null : $whole,
        ];
    }

    /**
     * Where to start telling two texts for the change to be seen: at the beginning, unless they say
     * the same for so long that it would be cut
     */
    private static function whereTheyDiffer(string $from, string $to): int
    {
        // Whole characters of the bytes both start with
        $same = mb_strlen(mb_strcut($from, 0, strspn($from ^ $to, "\0")));

        return $same > self::TEXT_LIMIT - self::BEFORE_THE_CHANGE ? $same - self::BEFORE_THE_CHANGE : 0;
    }

    private static function excerpt(string $text, int $start): string
    {
        return ($start > 0 ? '…' : '').Str::limit(mb_substr($text, $start), self::TEXT_LIMIT, '…');
    }

    /**
     * A stored value as people read it
     *
     * @param  array<string, UserModel>  $people
     */
    private static function value(string $field, ?string $value, array $people): string
    {
        if ($value === null) {
            return self::text('nothing');
        }

        return match ($field) {
            'balance', 'equity_amount', 'pending_amount', 'amount', 'source_amount', 'budget_amount', 'settled_amount', 'real_balance', 'book_balance',
            'requested_amount', 'granted_amount', 'received_before', 'spent_before', 'grant_received', 'grant_spent', 'grant_repaid',
            'surplus', 'net_worth', 'inventory_value', 'statement_closing' => TreasuryTexts::money(Money::fromCents((int) $value)),
            'equity_kind' => TreasuryTexts::text('categories.equity_kinds.'.$value),
            'pending_direction', 'pending_kind' => TreasuryTexts::text('opening.directions.'.$value),
            'kind' => TreasuryTexts::text('entries.kinds.'.$value),
            'movement' => TreasuryTexts::text('entries.movements.'.$value),
            'grant_status' => TreasuryTexts::text('grants.statuses.'.$value),
            'voucher_file' => VoucherFields::toldInHistory($value),
            'link' => LinkedRecords::describe(RecordLink::fromText($value)),
            'statement_format' => TreasuryTexts::text('statements.formats.'.$value),
            'source_method' => TreasuryTexts::text('payments.methods.'.$value),
            'occurred_on', 'source_paid_on', 'voucher_issued_on', 'reverses_occurred_on', 'starts_on', 'ends_on', 'assembly_on', 'checked_on',
            'granted_on', 'runs_from', 'runs_until', 'justify_by', 'statement_from', 'statement_to', 'statement_on' => implode('/', array_reverse(explode('-', $value))),
            self::PERSON => TreasuryTexts::person($people[$value] ?? null),
            'checked_at' => app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($value)),
            default => $value,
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
