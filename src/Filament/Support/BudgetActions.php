<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Impersonation\ReadOnlyActions;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\BudgetRefusal;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\BudgetRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * What is done to the budget of a fiscal year or of an activity, in the page of either. The service
 * checks everything again; a refusal is a notice.
 */
final class BudgetActions
{
    public const string START = 'startBudgetDraft';

    public const string EDIT = 'editBudgetDraft';

    public const string APPROVE = 'approveBudget';

    public const string FIX = 'fixBudget';

    public const string DELETE = 'deleteBudgetDraft';

    public const string VERSIONS = 'budgetVersions';

    /**
     * @param  Closure(string): string  $draftUrl  where a draft is written, given the id of what it is of
     */
    public static function start(Closure $draftUrl): Action
    {
        return Action::make(self::START)
            ->label(self::text('start.label'))
            ->icon('heroicon-o-pencil-square')
            ->authorize(static fn (): bool => Gate::allows('draft', TreasuryBudgetModel::class))
            ->hidden(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record, object $livewire): bool => (self::draftOf($record) instanceof TreasuryBudgetModel || ! self::takesChanges($record)) && ! OpenDialog::isOf($livewire, self::START, $record))
            ->modalHeading(self::text('start.heading'))
            ->modalDescription(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): string => self::text($record instanceof TreasuryActivityModel ? 'start.description_activity' : 'start.description_year'))
            ->schema([
                Radio::make('source')
                    ->label(self::text('start.source'))
                    ->options(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): array => TreasuryTexts::options('budgets.sources', self::offered($record)))
                    ->default(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): ?string => (self::service()->sources(self::owner($record))[0] ?? null)?->value)
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('start.label'))
            ->action(static function (Action $action, TreasuryFiscalYearModel|TreasuryActivityModel $record, array $data) use ($draftUrl): void {
                $leftOut = [];
                self::attempt($action, static function () use ($record, $data, &$leftOut): void {
                    $source = BudgetSource::tryFrom(is_string($data['source'] ?? null) ? $data['source'] : '') ?? throw new InvalidArgumentException('Unknown source');
                    $leftOut = self::service()->startDraft(self::owner($record), $source, EntryActions::actor())->leftOut;
                });

                if ($leftOut !== []) {
                    Notification::make()->warning()->title(self::text('start.left_out', ['names' => implode(', ', $leftOut)]))->persistent()->send();
                }

                $action->redirect($draftUrl($record->id));
            });
    }

    /**
     * @param  Closure(string): string  $draftUrl  as in start()
     */
    public static function edit(Closure $draftUrl): Action
    {
        return Action::make(self::EDIT)
            ->label(self::text('edit.label'))
            ->icon('heroicon-o-pencil-square')
            ->authorize(static fn (): bool => Gate::allows('draft', TreasuryBudgetModel::class))
            ->visible(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): bool => self::draftOf($record) instanceof TreasuryBudgetModel && self::takesChanges($record))
            ->url(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): string => $draftUrl($record->id));
    }

    /**
     * «Aprobar el presupuesto» of a fiscal year: it cannot be undone, so there is a box to tick
     */
    public static function approve(): Action
    {
        return self::deciding(self::APPROVE, 'approve', [
            DatePicker::make('assembly_on')
                ->label(self::text('fields.assembly_on'))
                ->native(false)
                ->displayFormat('d/m/Y')
                ->maxDate(static fn (): string => app(TimezoneServiceInterface::class)->today()->format('Y-m-d'))
                ->live()
                ->required(),

            TextInput::make('minutes')
                ->label(self::text('fields.minutes'))
                ->helperText(self::text('helpers.minutes'))
                ->maxLength(Budget::MINUTES_MAX_LENGTH)
                ->live(onBlur: true)
                ->required()
                // `required` lets Unicode spaces through
                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || CatalogueName::normalise($value) === '') {
                        $fail(TreasuryTexts::text('validation.blank'));
                    }
                }),

            // Told and let through: it is how a day mistyped in the version in force is put right
            Callout::make(self::text('approve.earlier'))
                ->description(static fn (Get $get, TreasuryFiscalYearModel $record): ?string => self::laterAssembly($get('assembly_on'), $record))
                ->danger()
                // The one of its colour is a cross, as if it were refused
                ->icon('heroicon-o-exclamation-triangle')
                ->visible(static fn (Get $get, TreasuryFiscalYearModel $record): bool => self::laterAssembly($get('assembly_on'), $record) !== null),

            // In words and large, where a slip in the day is seen: this version keeps it for good. The
            // theme of the panel does not compile the classes of the module
            Callout::make(static fn (Get $get): HtmlString => new HtmlString('<span style="font-size: 1.25rem; line-height: 1.75rem; font-weight: 600">'.e(self::assembly($get('assembly_on'), $get('minutes')) ?? '').'</span>'))
                ->description(self::text('approve.check'))
                ->warning()
                ->visible(static fn (Get $get): bool => self::assembly($get('assembly_on'), $get('minutes')) !== null),

            Checkbox::make('confirmation')
                ->label(self::text('approve.confirmation'))
                ->accepted()
                ->required(),
        ], static function (string $id, string $read, array $data): void {
            $text = static fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';

            self::service()->approve($id, VoucherFields::day($text('assembly_on')) ?? throw new InvalidArgumentException('An assembly has a day'), $text('minutes'), $read, EntryActions::actor());
        });
    }

    /**
     * «Fijar el presupuesto» of an activity: another version may follow it, so a dialog is enough
     */
    public static function fix(): Action
    {
        return self::deciding(self::FIX, 'fix', [], static function (string $id, string $read): void {
            self::service()->fix($id, $read, EntryActions::actor());
        });
    }

    public static function delete(): Action
    {
        return Action::make(self::DELETE)
            ->label(self::text('delete.label'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize(static fn (): bool => Gate::allows('draft', TreasuryBudgetModel::class))
            ->hidden(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record, object $livewire): bool => ! self::draftOf($record) instanceof TreasuryBudgetModel && ! OpenDialog::isOf($livewire, self::DELETE, $record))
            ->modalHeading(self::text('delete.heading'))
            ->modalDescription(self::text('delete.description'))
            ->fillForm(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): array => self::readDraft($record))
            ->schema([
                ...self::draftRead(),
                Checkbox::make('confirmation')
                    ->label(TreasuryTexts::text('common.delete_confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('delete.label'))
            ->successNotificationTitle(self::text('delete.done'))
            ->action(static function (Action $action, TreasuryFiscalYearModel|TreasuryActivityModel $record, array $data): void {
                self::attempt($action, static function () use ($record, $data): void {
                    self::service()->deleteDraft(self::owner($record), self::readIn($data), EntryActions::actor());
                });
                $record->unsetRelation('budgets');
                $action->success();
            });
    }

    /**
     * «Versiones»: every one approved or fixed, as it was
     */
    public static function versions(): Action
    {
        return ReadOnlyActions::allow(Action::make(self::VERSIONS)
            ->label(self::text('versions.label'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->authorize(static fn (): bool => Gate::allows('viewAny', TreasuryBudgetModel::class))
            ->visible(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): bool => self::currentOf($record) instanceof TreasuryBudgetModel)
            ->slideOver()
            ->modalHeading(self::text('versions.label'))
            ->modalContent(static function (TreasuryFiscalYearModel|TreasuryActivityModel $record): View {
                /** @var view-string $view */
                $view = 'treasury::filament.budget-versions';
                $versions = $record->budgets->reject(static fn (TreasuryBudgetModel $budget): bool => $budget->isDraft())->loadMissing(['lines.category', 'decider']);

                return view($view, ['versions' => array_values($versions->map(static fn (TreasuryBudgetModel $budget): array => [
                    'title' => self::title($budget),
                    'by' => self::decidedBy($budget),
                    'table' => BudgetTables::version($budget),
                ])->all())]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(TreasuryTexts::text('history.close')));
    }

    /**
     * «Versión 2, aprobada en la asamblea del 14/03/2027 (Acta 1/2027)»
     */
    public static function title(TreasuryBudgetModel $budget): string
    {
        return self::text('versions.'.$budget->status, [
            'version' => (string) $budget->version,
            'day' => $budget->assembly_on?->format('d/m/Y') ?? '',
            'minutes' => (string) $budget->minutes,
        ]);
    }

    /**
     * Who approved or fixed it here, and when
     */
    public static function decidedBy(TreasuryBudgetModel $budget): string
    {
        return TreasuryTexts::text('history.by', [
            'who' => TreasuryTexts::person($budget->decider),
            'when' => $budget->decided_at === null ? '' : app(TimezoneServiceInterface::class)->format($budget->decided_at),
        ]);
    }

    public static function draftOf(TreasuryFiscalYearModel|TreasuryActivityModel $record): ?TreasuryBudgetModel
    {
        return $record->budgets->first(static fn (TreasuryBudgetModel $budget): bool => $budget->isDraft());
    }

    /**
     * The version in force
     */
    public static function currentOf(TreasuryFiscalYearModel|TreasuryActivityModel $record): ?TreasuryBudgetModel
    {
        return $record->budgets->first(static fn (TreasuryBudgetModel $budget): bool => ! $budget->isDraft());
    }

    public static function takesChanges(TreasuryFiscalYearModel|TreasuryActivityModel $record): bool
    {
        return $record instanceof TreasuryFiscalYearModel ? $record->isOpen() : ! $record->isArchived();
    }

    public static function owner(TreasuryFiscalYearModel|TreasuryActivityModel $record): BudgetOwner
    {
        return $record instanceof TreasuryFiscalYearModel ? BudgetOwner::fiscalYear($record->id) : BudgetOwner::activity($record->id);
    }

    public static function refusal(BudgetRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    /**
     * Approving or fixing the draft, shown whole in the dialog
     *
     * @param  list<Component>  $fields
     * @param  Closure(string, string, array<string, mixed>): void  $decide  given the id of what it is of, the draft that was read and what was written
     */
    private static function deciding(string $name, string $text, array $fields, Closure $decide): Action
    {
        return Action::make($name)
            ->label(self::text($text.'.label'))
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->authorize(static fn (): bool => Gate::allows($text, TreasuryBudgetModel::class))
            ->hidden(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record, object $livewire): bool => (! self::draftOf($record) instanceof TreasuryBudgetModel || ! self::takesChanges($record)) && ! OpenDialog::isOf($livewire, $name, $record))
            ->modalHeading(self::text($text.'.heading'))
            ->modalDescription(self::text($text.'.description'))
            ->fillForm(static function (Action $action, TreasuryFiscalYearModel|TreasuryActivityModel $record): array {
                $read = self::readDraft($record);

                // Told instead of opening the dialog
                if (self::draftOf($record)?->lines->isEmpty() === true) {
                    EntryActions::tell(self::refusal(BudgetRefusal::IsEmpty));
                    $action->halt();
                }

                return $read;
            })
            ->schema([
                ...self::draftRead(),
                ...$fields,
            ])
            ->modalSubmitActionLabel(self::text($text.'.label'))
            ->successNotificationTitle(self::text($text.'.done'))
            ->action(static function (Action $action, TreasuryFiscalYearModel|TreasuryActivityModel $record, array $data) use ($decide): void {
                self::attempt($action, static function () use ($record, $data, $decide): void {
                    $decide($record->id, self::readIn($data), $data);
                });
                $record->unsetRelation('budgets');
                $action->success();
            });
    }

    /**
     * What a dialog about the draft is filled with. Its lines are read again afterwards, never before:
     * when somebody writes in between, what is shown is newer than what was read and it is refused,
     * rather than decided as it was not shown.
     *
     * @return array{read: string}
     */
    private static function readDraft(TreasuryFiscalYearModel|TreasuryActivityModel $record): array
    {
        $draft = app(BudgetRepositoryInterface::class)->draftOf(self::owner($record));
        $read = $draft instanceof Budget ? self::service()->fingerprint($draft) : '';
        $record->unsetRelation('budgets');

        return ['read' => $read];
    }

    /**
     * The draft whole, and which one it was when the dialog was opened: the service refuses another
     *
     * @return list<Component>
     */
    private static function draftRead(): array
    {
        return [Hidden::make('read'), BudgetSections::draftTable()];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function readIn(array $data): string
    {
        return is_string($data['read'] ?? null) ? $data['read'] : '';
    }

    /**
     * What the service refuses is a notice, and stops the action
     *
     * @param  Closure(): void  $write
     */
    private static function attempt(Action $action, Closure $write): void
    {
        try {
            $write();
        } catch (BudgetRefusedException $refused) {
            EntryActions::tell(self::refusal($refused->reason));
            $action->halt();
        } catch (ActivityNotFoundException) {
            EntryActions::tell(TreasuryTexts::text('activities.gone'));
            $action->halt();
        } catch (FiscalYearNotFoundException) {
            EntryActions::tell(self::text('year_gone'));
            $action->halt();
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            EntryActions::tell(TreasuryTexts::text('validation.not_saved'));
            $action->halt();
        }
    }

    /**
     * "Asamblea del 14 de marzo de 2027, Acta 1/2027". Null until both are written
     */
    private static function assembly(mixed $day, mixed $minutes): ?string
    {
        $day = self::day($day);
        $minutes = is_string($minutes) ? CatalogueName::normalise($minutes) : '';

        return ! $day instanceof DateTimeImmutable || $minutes === '' ? null : self::text('approve.assembly', ['day' => self::inWords($day), 'minutes' => $minutes]);
    }

    /**
     * Which version is in force and of which day, when the one written is earlier
     */
    private static function laterAssembly(mixed $day, TreasuryFiscalYearModel $record): ?string
    {
        $day = self::day($day);
        $current = self::currentOf($record);
        $held = $current?->assembly_on;

        return ! $day instanceof DateTimeImmutable || ! $current instanceof TreasuryBudgetModel || $held === null || $day->format('Y-m-d') >= $held->format('Y-m-d')
            ? null
            : self::text('approve.earlier_than', ['version' => (string) $current->version, 'day' => self::inWords($held)]);
    }

    private static function day(mixed $written): ?DateTimeImmutable
    {
        try {
            return VoucherFields::day(is_string($written) && $written !== '' ? $written : null);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function inWords(DateTimeInterface $day): string
    {
        return Carbon::instance($day)->isoFormat('LL');
    }

    /**
     * With nothing to start from any more, all of them: the service says what somebody did meanwhile,
     * rather than the field that the choice is not valid
     *
     * @return list<BudgetSource>
     */
    private static function offered(TreasuryFiscalYearModel|TreasuryActivityModel $record): array
    {
        $sources = self::service()->sources(self::owner($record));

        return $sources === [] ? BudgetSource::cases() : $sources;
    }

    private static function service(): BudgetServiceInterface
    {
        return app(BudgetServiceInterface::class);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('budgets.'.$key, $replace);
    }
}
