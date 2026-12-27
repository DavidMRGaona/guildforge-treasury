<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Support\AnnualAccountsTexts;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\ClosingActions;
use Modules\Treasury\Filament\Support\ClosingExport;
use Modules\Treasury\Filament\Support\ClosingNotices;
use Modules\Treasury\Filament\Support\ClosingTables;
use Modules\Treasury\Filament\Support\RecordTexts;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * The accounts of a fiscal year: while it is open, what they would be if it was closed now, with
 * what to look at before; once closed, the copy that was kept. Seen with any treasury permission.
 */
final class ViewClosing extends Page
{
    use HasKnowledgeGuideAction;
    use InteractsWithRecord;
    use TellsWhenGone;

    protected static string $resource = FiscalYearResource::class;

    /** Worked out once per request, and again when something was done in it */
    private ?YearAccountsDTO $closing = null;

    private ?bool $isReadable = null;

    public function mount(int|string $record): void
    {
        abort_unless(is_string($record) && Str::isUuid($record), 404);
        $this->record = $this->resolveRecord($record);
        abort_unless(FiscalYearResource::canView($this->record), 403);
    }

    public function getTitle(): string
    {
        return $this->text($this->year()->isOpen() ? 'title_open' : 'title', ['year' => $this->year()->label]);
    }

    public function getBreadcrumb(): string
    {
        return $this->text('breadcrumb');
    }

    public function closing(): YearAccountsDTO
    {
        return $this->closing ??= app(ClosingServiceInterface::class)->show($this->year()->id);
    }

    /**
     * Whether there is anything to show: the copy of a closed year, or the one an open year starts
     * from, may not be there. Nothing is worked out in its place.
     */
    public function isReadable(): bool
    {
        if ($this->isReadable === null) {
            try {
                $this->closing();
                $this->isReadable = true;
            } catch (AnnualAccountsUnavailableException) {
                $this->isReadable = false;
            }
        }

        return $this->isReadable;
    }

    public function readAgain(): void
    {
        $this->closing = null;
        $this->isReadable = null;
        $this->year()->refresh();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make($this->text('unreadable.title'))
                ->description(fn (): string => $this->text(match ($this->year()->status) {
                    FiscalYearStatus::Open->value => 'unreadable.earlier',
                    FiscalYearStatus::Closed->value => 'unreadable.closed',
                    default => 'unreadable.approved',
                }))
                ->danger()
                ->hidden($this->isReadable(...)),
            Callout::make(TreasuryTexts::text('years.outdated.explained'))
                ->warning()
                ->visible(fn (): bool => $this->year()->outdated_since !== null),
            Callout::make(fn (): string => (string) AnnualAccountsTexts::nameRemoved($this->year()->annualAccounts))
                ->info()
                ->visible(fn (): bool => AnnualAccountsTexts::nameRemoved($this->year()->annualAccounts) !== null),
            Callout::make(fn (): string => (string) ClosingActions::refusalOf($this->year()))
                ->description($this->text('preview'))
                ->info()
                ->visible(fn (): bool => $this->year()->isOpen() && ClosingActions::refusalOf($this->year()) !== null),
            $this->notices('notices.heading', 'notices.description', fn (): array => ClosingNotices::of($this->year(), $this->closing()))
                ->visible(fn (): bool => $this->year()->isOpen() && $this->isReadable()),
            $this->notices('notices.waiting_heading', 'notices.waiting_description', fn (): array => ClosingNotices::whileItWaits($this->closing()))
                ->visible(fn (): bool => $this->year()->status === FiscalYearStatus::Closed->value && $this->isReadable() && ClosingNotices::whileItWaits($this->closing()) !== []),
            Section::make($this->text('pendings.title'))
                ->description($this->text('pendings.description'))
                ->headerActions([
                    Action::make('pendings')
                        ->label($this->text('pendings.see'))
                        ->color('gray')
                        ->url(TreasuryPendingResource::getUrl()),
                    Action::make('addPending')
                        ->label($this->text('pendings.add'))
                        ->visible(static fn (): bool => TreasuryPendingResource::canCreate())
                        ->url(TreasuryPendingResource::getUrl('create')),
                ])
                ->visible(fn (): bool => $this->year()->isOpen()),
            Tabs::make('accounts')
                ->contained(false)
                ->visible($this->isReadable(...))
                ->tabs([
                    $this->tab('summary', [
                        ...$this->standing(),
                        $this->table(ClosingTables::summary(...)),
                        $this->section('checks', static fn (AnnualAccounts $accounts): ?array => $accounts->checks === [] ? null : ClosingTables::checks($accounts->checks)),
                    ]),
                    $this->tab('result', [
                        $this->table(static fn (AnnualAccounts $accounts): array => ClosingTables::result($accounts->result)),
                        $this->section('lines', static fn (AnnualAccounts $accounts): ?array => $accounts->result->categories === [] ? null : ClosingTables::lines($accounts->result)),
                    ]),
                    $this->tab('balance', [$this->table(static fn (AnnualAccounts $accounts): array => ClosingTables::balance($accounts->balance))]),
                    $this->tab('budget', [
                        TextEntry::make('budget_version')->label($this->text('budget_version'))->hiddenLabel()->state(fn (): string => $this->budget()),
                        $this->table(static fn (AnnualAccounts $accounts): array => ClosingTables::budget($accounts->budget)),
                    ]),
                    $this->tab('activities', [$this->tableOrNothing('activities', static fn (AnnualAccounts $accounts): array => ClosingTables::activities($accounts->activities))]),
                    $this->tab('grants', [$this->tableOrNothing('grants', static fn (AnnualAccounts $accounts): array => ClosingTables::grants($accounts->grants))]),
                    $this->tab('report', [
                        TextEntry::make('report')
                            ->label($this->text('tabs.report'))
                            ->hiddenLabel()
                            ->state(fn (): ?string => $this->closing()->report->text)
                            ->extraAttributes(['style' => 'white-space: pre-line; overflow-wrap: anywhere'])
                            ->placeholder($this->text('report.none')),
                        TextEntry::make('inventory')
                            ->label($this->text('report.inventory'))
                            ->visible(fn (): bool => $this->closing()->report->inventoryValue instanceof Money)
                            ->state(fn (): string => TreasuryTexts::money($this->closing()->report->inventoryValue ?? Money::zero()))
                            ->helperText(fn (): ?string => $this->closing()->report->inventoryReference),
                    ]),
                ]),
        ]);
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            ClosingActions::close(),
            ClosingActions::approve(),
            ClosingActions::report(),
            ClosingExport::menu(),
            // Reopening is not one more step: it stays out of the way
            ActionGroup::make([
                ChangeHistory::closing(),
                ClosingActions::reopen(),
            ]),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.closing')]),
        ];
    }

    protected function goneText(): string
    {
        return 'budgets.year_gone';
    }

    /**
     * @param  Closure(): list<array<string, mixed>>  $which
     */
    private function notices(string $title, string $description, Closure $which): Section
    {
        /** @var view-string $view */
        $view = 'treasury::filament.grant-notices';

        return Section::make($this->text($title))
            ->description($this->text($description))
            ->icon('heroicon-o-exclamation-triangle')
            ->iconColor('warning')
            ->schema([View::make($view)->viewData(static fn (): array => ['notices' => $which()])]);
    }

    /**
     * Who closed it and when, and what the general assembly said
     *
     * @return list<Component>
     */
    private function standing(): array
    {
        $row = fn (): ?TreasuryAnnualAccountsModel => $this->year()->annualAccounts;
        $by = static fn (?TreasuryAnnualAccountsModel $accounts): string => $accounts?->closed_at === null ? '' : TreasuryTexts::text('history.by', [
            'who' => TreasuryTexts::person($accounts->closer),
            'when' => app(TimezoneServiceInterface::class)->format($accounts->closed_at),
        ]);

        return [
            TextEntry::make('closed')
                ->label($this->text('closed_by'))
                ->visible(fn (): bool => ! $this->year()->isOpen())
                ->state(static fn (): string => $by($row())),
            TextEntry::make('assembly')
                ->label($this->text('approved_in'))
                ->visible(static fn (): bool => $row()?->assembly_on !== null)
                ->state(fn (): string => $this->text('assembly', ['day' => $row()?->assembly_on?->format('d/m/Y') ?? '', 'minutes' => (string) $row()?->minutes])),
            TextEntry::make('records')
                ->label($this->text('records.label'))
                ->visible(fn (): bool => $this->year()->isApproved())
                ->state(fn (): string => RecordTexts::ofYear($this->year()->id)),
        ];
    }

    private function budget(): string
    {
        $budget = $this->closing()->accounts->budget;

        return $budget->version === null
            ? TreasuryTexts::text('budgets.states.none_approved')
            : TreasuryTexts::text('budgets.versions.approved', ['version' => (string) $budget->version, 'day' => $budget->assemblyOn?->format('d/m/Y') ?? '', 'minutes' => (string) $budget->minutes]);
    }

    /**
     * @param  list<Component>  $schema
     */
    private function tab(string $name, array $schema): Tab
    {
        return Tab::make($name)->label($this->text('tabs.'.$name))->schema([Section::make()->schema($schema)]);
    }

    /**
     * @param  Closure(AnnualAccounts): array<string, mixed>  $table
     */
    private function table(Closure $table): View
    {
        /** @var view-string $view */
        $view = 'treasury::filament.budget-table';

        return View::make($view)->viewData(fn (): array => ['table' => $table($this->closing()->accounts)]);
    }

    /**
     * One with a heading, that is not there when it has nothing to tell
     *
     * @param  Closure(AnnualAccounts): (array<string, mixed>|null)  $table
     */
    private function section(string $name, Closure $table): Section
    {
        return Section::make($this->text($name.'.title'))
            ->description($this->text($name.'.description'))
            ->visible(fn (): bool => $table($this->closing()->accounts) !== null)
            ->schema([$this->table(static fn (AnnualAccounts $accounts): array => $table($accounts) ?? [])]);
    }

    /**
     * @param  Closure(AnnualAccounts): array{rows: list<mixed>}  $table
     */
    private function tableOrNothing(string $name, Closure $table): Component
    {
        $isEmpty = fn (): bool => $table($this->closing()->accounts)['rows'] === [];

        return Section::make()
            ->contained(false)
            ->schema([
                TextEntry::make('no_'.$name)->label($this->text('tabs.'.$name))->hiddenLabel()->state($this->text($name.'.none'))->visible($isEmpty),
                $this->table($table)->hidden($isEmpty),
            ]);
    }

    private function year(): TreasuryFiscalYearModel
    {
        $year = $this->getRecord();
        assert($year instanceof TreasuryFiscalYearModel);

        return $year;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('closing.'.$key, $replace);
    }
}
