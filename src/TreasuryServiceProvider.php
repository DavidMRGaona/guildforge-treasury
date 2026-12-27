<?php

declare(strict_types=1);

namespace Modules\Treasury;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Modules\DTOs\PermissionDTO;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Payments\Events\PaymentAnnounced;
use App\Infrastructure\Media\Observers\RefreshMediaUsagesObserver;
use App\Modules\ModuleServiceProvider;
use Filament\Pages\Page;
use Filament\Widgets\Widget;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Application\Services\BalanceCheckStandingsInterface;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\HistoryRetentionInterface;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Application\Services\PayersInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Application\Services\RecordRetentionInterface;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Application\Services\StatementStandingsInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Application\Services\VoucherFilesInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Console\Commands\RemindGrantDeadlines;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\AnnualAccountsRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BalanceCheckRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\Repositories\OpeningRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\Repositories\SourcePaymentRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementMatchRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Filament\Media\VoucherMediaSource;
use Modules\Treasury\Filament\Pages\RemoveNamePage;
use Modules\Treasury\Filament\Pages\TreasurySettingsPage;
use Modules\Treasury\Filament\Widgets\GrantsToJustifyWidget;
use Modules\Treasury\Filament\Widgets\TreasuryBalancesWidget;
use Modules\Treasury\Infrastructure\Archives\VoucherArchives;
use Modules\Treasury\Infrastructure\Archives\VoucherArchiveWatch;
use Modules\Treasury\Infrastructure\Legal\TreasuryPolicyPieces;
use Modules\Treasury\Infrastructure\Names\NameRemoval;
use Modules\Treasury\Infrastructure\Names\NameSearch;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentAccountRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentAnnualAccountsRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentBalanceCheckRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentBudgetRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentCategoryRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentChangeLog;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentEntryRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentFiscalYearRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentGrantRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentOpeningRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentPendingRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentSourcePaymentRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentStatementMatchRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentStatementRepository;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories\EloquentVoucherRepository;
use Modules\Treasury\Infrastructure\PersonalData\ActionsPersonalDataSource;
use Modules\Treasury\Infrastructure\PersonalData\NamesPersonalDataSource;
use Modules\Treasury\Infrastructure\Services\AccountService;
use Modules\Treasury\Infrastructure\Services\ActivityService;
use Modules\Treasury\Infrastructure\Services\BalanceCheckService;
use Modules\Treasury\Infrastructure\Services\BalanceCheckStandings;
use Modules\Treasury\Infrastructure\Services\BudgetService;
use Modules\Treasury\Infrastructure\Services\CategoryService;
use Modules\Treasury\Infrastructure\Services\ClosingService;
use Modules\Treasury\Infrastructure\Services\EntryService;
use Modules\Treasury\Infrastructure\Services\FiscalYearService;
use Modules\Treasury\Infrastructure\Services\GrantAccount;
use Modules\Treasury\Infrastructure\Services\GrantFigures;
use Modules\Treasury\Infrastructure\Services\GrantReminders;
use Modules\Treasury\Infrastructure\Services\GrantService;
use Modules\Treasury\Infrastructure\Services\HistoryRetention;
use Modules\Treasury\Infrastructure\Services\OpeningService;
use Modules\Treasury\Infrastructure\Services\Payers;
use Modules\Treasury\Infrastructure\Services\PaymentFollower;
use Modules\Treasury\Infrastructure\Services\PaymentSources;
use Modules\Treasury\Infrastructure\Services\PendingService;
use Modules\Treasury\Infrastructure\Services\RecordRetention;
use Modules\Treasury\Infrastructure\Services\SettlementService;
use Modules\Treasury\Infrastructure\Services\StatementImportService;
use Modules\Treasury\Infrastructure\Services\StatementLineService;
use Modules\Treasury\Infrastructure\Services\StatementMatchService;
use Modules\Treasury\Infrastructure\Services\StatementStandings;
use Modules\Treasury\Infrastructure\Services\TreasuryBalances;
use Modules\Treasury\Infrastructure\Services\TreasuryReceivedGrants;
use Modules\Treasury\Infrastructure\Services\TreasurySettingsService;
use Modules\Treasury\Infrastructure\Services\VoucherFiles;
use Modules\Treasury\Infrastructure\Services\VoucherService;
use Modules\Treasury\Jobs\ForgetOldHistoryJob;
use Modules\Treasury\Jobs\ForgetOldRecordsJob;
use Modules\Treasury\Jobs\LookOverStatementsJob;
use Modules\Treasury\Jobs\PassAllPaymentsJob;
use Modules\Treasury\Jobs\PruneVoucherArchivesJob;
use Modules\Treasury\Listeners\NoteAnnouncedPayment;
use Modules\Treasury\Policies\TreasuryAccountPolicy;
use Modules\Treasury\Policies\TreasuryActivityPolicy;
use Modules\Treasury\Policies\TreasuryBalanceCheckPolicy;
use Modules\Treasury\Policies\TreasuryBudgetPolicy;
use Modules\Treasury\Policies\TreasuryCategoryPolicy;
use Modules\Treasury\Policies\TreasuryEntryPolicy;
use Modules\Treasury\Policies\TreasuryFiscalYearPolicy;
use Modules\Treasury\Policies\TreasuryGrantPolicy;
use Modules\Treasury\Policies\TreasuryPendingPolicy;
use Modules\Treasury\Policies\TreasuryStatementImportPolicy;
use Modules\Treasury\Policies\TreasuryStatementLinePolicy;

/**
 * Treasury («Tesorería»): the accounts every association has to keep and its general assembly
 * approves each year (LO 1/2002, art. 14). A panel tool for the board; resources are discovered
 * from src/Filament/Resources.
 */
final class TreasuryServiceProvider extends ModuleServiceProvider
{
    /** Mail category: the deadlines to justify the grants */
    public const string MAIL_GRANTS = 'treasury.grants';

    /** Notice category, only in the bell: what became of the ZIP of vouchers somebody asked for */
    public const string MAIL_VOUCHERS = 'treasury.vouchers';

    /** Rate limit of the files of the vouchers, per account */
    public const string VOUCHERS_LIMITER = 'treasury-vouchers';

    public function moduleName(): string
    {
        return 'treasury';
    }

    public function register(): void
    {
        parent::register();

        $this->app->bind(AccountRepositoryInterface::class, EloquentAccountRepository::class);
        $this->app->bind(ActivityRepositoryInterface::class, EloquentActivityRepository::class);
        $this->app->bind(AnnualAccountsRepositoryInterface::class, EloquentAnnualAccountsRepository::class);
        $this->app->bind(BalanceCheckRepositoryInterface::class, EloquentBalanceCheckRepository::class);
        $this->app->bind(BudgetRepositoryInterface::class, EloquentBudgetRepository::class);
        $this->app->bind(CategoryRepositoryInterface::class, EloquentCategoryRepository::class);
        $this->app->bind(ChangeLogInterface::class, EloquentChangeLog::class);
        $this->app->bind(EntryRepositoryInterface::class, EloquentEntryRepository::class);
        $this->app->bind(FiscalYearRepositoryInterface::class, EloquentFiscalYearRepository::class);
        $this->app->bind(GrantRepositoryInterface::class, EloquentGrantRepository::class);
        $this->app->bind(OpeningRepositoryInterface::class, EloquentOpeningRepository::class);
        $this->app->bind(PendingRepositoryInterface::class, EloquentPendingRepository::class);
        $this->app->bind(SourcePaymentRepositoryInterface::class, EloquentSourcePaymentRepository::class);
        $this->app->bind(StatementMatchRepositoryInterface::class, EloquentStatementMatchRepository::class);
        $this->app->bind(StatementRepositoryInterface::class, EloquentStatementRepository::class);
        $this->app->bind(VoucherRepositoryInterface::class, EloquentVoucherRepository::class);
        $this->app->bind(AccountServiceInterface::class, AccountService::class);
        $this->app->bind(ActivityServiceInterface::class, ActivityService::class);
        $this->app->bind(BalanceCheckServiceInterface::class, BalanceCheckService::class);
        $this->app->bind(BalanceCheckStandingsInterface::class, BalanceCheckStandings::class);
        $this->app->bind(BudgetServiceInterface::class, BudgetService::class);
        $this->app->bind(CategoryServiceInterface::class, CategoryService::class);
        $this->app->bind(ClosingServiceInterface::class, ClosingService::class);
        $this->app->bind(EntryServiceInterface::class, EntryService::class);
        $this->app->bind(FiscalYearServiceInterface::class, FiscalYearService::class);
        $this->app->bind(GrantAccountInterface::class, GrantAccount::class);
        $this->app->bind(GrantFiguresInterface::class, GrantFigures::class);
        $this->app->bind(GrantRemindersInterface::class, GrantReminders::class);
        $this->app->bind(GrantServiceInterface::class, GrantService::class);
        $this->app->bind(HistoryRetentionInterface::class, HistoryRetention::class);
        $this->app->bind(RecordRetentionInterface::class, RecordRetention::class);
        $this->app->bind(NameRemovalInterface::class, NameRemoval::class);
        $this->app->bind(NameSearchInterface::class, NameSearch::class);
        $this->app->bind(OpeningServiceInterface::class, OpeningService::class);
        $this->app->bind(PayersInterface::class, Payers::class);
        $this->app->bind(PaymentFollowerInterface::class, PaymentFollower::class);
        $this->app->bind(PaymentSourcesInterface::class, PaymentSources::class);
        $this->app->bind(PendingServiceInterface::class, PendingService::class);
        $this->app->bind(SettlementServiceInterface::class, SettlementService::class);
        $this->app->bind(StatementImportServiceInterface::class, StatementImportService::class);
        $this->app->bind(StatementLineServiceInterface::class, StatementLineService::class);
        $this->app->bind(StatementMatchServiceInterface::class, StatementMatchService::class);
        $this->app->bind(StatementStandingsInterface::class, StatementStandings::class);
        $this->app->bind(TreasuryBalancesInterface::class, TreasuryBalances::class);
        $this->app->bind(VoucherArchivesInterface::class, VoucherArchives::class);
        $this->app->scoped(VoucherArchiveWatch::class);
        $this->app->bind(VoucherFilesInterface::class, VoucherFiles::class);
        $this->app->bind(VoucherServiceInterface::class, VoucherService::class);
        $this->app->bind(TreasurySettingsInterface::class, TreasurySettingsService::class);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([RemindGrantDeadlines::class]);
        }

        Event::listen(PaymentAnnounced::class, NoteAnnouncedPayment::class);
        $this->keepMediaUsagesUpToDate();
        $this->watchVoucherArchives();
        RateLimiter::for(self::VOUCHERS_LIMITER, static fn (Request $request): array => [
            Limit::perMinute(60)->by('minute:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            Limit::perHour(600)->by('hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
        ]);

        // Only when the scheduler is resolved, so web requests do not build it. At the hours people see:
        // the display zone, not the server's
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $zone = app(TimezoneServiceInterface::class)->displayTimezone();

            $schedule->job(new PassAllPaymentsJob)->dailyAt('04:30')->timezone($zone)->name('treasury:payments');
            // Once the payments of the night are in the ledger, for the fees to go with their line
            $schedule->job(new LookOverStatementsJob)->dailyAt('05:00')->timezone($zone)->name('treasury:statements');
            $schedule->job(new ForgetOldHistoryJob)->dailyAt('05:15')->timezone($zone)->name('treasury:history');
            $schedule->job(new ForgetOldRecordsJob)->dailyAt('05:30')->timezone($zone)->name('treasury:records');
            $schedule->job(new PruneVoucherArchivesJob)->hourly()->name('treasury:voucher-archives');
            // In the morning: it also sends mails
            $schedule->command('treasury:remind-grants')->dailyAt('07:30')->timezone($zone)->withoutOverlapping(60);
        });
    }

    /**
     * @return array<MailCategoryDTO>
     */
    public function registerMailCategories(): array
    {
        return [
            MailCategoryDTO::optional(
                key: self::MAIL_GRANTS,
                section: 'treasury::messages.title',
                label: 'treasury::messages.grants.reminders.category',
                description: 'treasury::messages.grants.reminders.category_description',
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)->can($user, TreasuryPermissions::MANAGE),
                icon: 'credit-card',
                site: true,
            ),
            MailCategoryDTO::optional(
                key: self::MAIL_VOUCHERS,
                section: 'treasury::messages.title',
                label: 'treasury::messages.grants.vouchers.notices.category',
                description: 'treasury::messages.grants.vouchers.notices.category_description',
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)->can($user, TreasuryPermissions::VIEW_ANY),
                icon: 'credit-card',
                site: true,
                mail: false,
            ),
        ];
    }

    /**
     * @return array<class-string<MediaUsageSourceInterface>>
     */
    public function registerMediaSources(): array
    {
        return [VoucherMediaSource::class];
    }

    /**
     * The grants of the association, for the modules that show them (core#1026)
     *
     * @return class-string<ReceivedGrantsProviderInterface>
     */
    public function registerReceivedGrantsProvider(): string
    {
        return TreasuryReceivedGrants::class;
    }

    /**
     * @return array<class-string<PersonalDataSourceInterface>>
     */
    public function registerPersonalDataSources(): array
    {
        return [ActionsPersonalDataSource::class, NamesPersonalDataSource::class];
    }

    /**
     * @return array<class-string<PrivacyPolicyPiecesInterface>>
     */
    public function registerPrivacyPolicyPieces(): array
    {
        return [TreasuryPolicyPieces::class];
    }

    /**
     * @return array<class-string, class-string>
     */
    public function registerPolicies(): array
    {
        return [
            TreasuryFiscalYearModel::class => TreasuryFiscalYearPolicy::class,
            TreasuryAccountModel::class => TreasuryAccountPolicy::class,
            TreasuryActivityModel::class => TreasuryActivityPolicy::class,
            TreasuryBalanceCheckModel::class => TreasuryBalanceCheckPolicy::class,
            TreasuryBudgetModel::class => TreasuryBudgetPolicy::class,
            TreasuryCategoryModel::class => TreasuryCategoryPolicy::class,
            TreasuryEntryModel::class => TreasuryEntryPolicy::class,
            TreasuryGrantModel::class => TreasuryGrantPolicy::class,
            TreasuryPendingModel::class => TreasuryPendingPolicy::class,
            TreasuryStatementImportModel::class => TreasuryStatementImportPolicy::class,
            TreasuryStatementLineModel::class => TreasuryStatementLinePolicy::class,
        ];
    }

    /**
     * @return array<class-string<Page>>
     */
    public function registerFilamentPages(): array
    {
        return [TreasurySettingsPage::class, RemoveNamePage::class];
    }

    /**
     * @return array<class-string<Widget>>
     */
    public function registerFilamentWidgets(): array
    {
        return [TreasuryBalancesWidget::class, GrantsToJustifyWidget::class];
    }

    public function getSettingsPage(): string
    {
        return TreasurySettingsPage::class;
    }

    /**
     * None is suggested for any role: an administrator gives them to the roles of the board
     *
     * @return array<PermissionDTO>
     */
    public function registerPermissions(): array
    {
        $permissions = [];

        foreach (['view_any', 'manage', 'close'] as $action) {
            $permissions[] = new PermissionDTO(
                name: 'treasury.'.$action,
                label: __('treasury::messages.permissions.'.$action),
                group: __('treasury::messages.title'),
                description: __('treasury::messages.permissions.'.$action.'_description'),
                module: $this->moduleName(),
            );
        }

        return $permissions;
    }

    /**
     * The media library learns at once which file each voucher has; one with only its link has none
     */
    private function keepMediaUsagesUpToDate(): void
    {
        $observer = new RefreshMediaUsagesObserver(
            VoucherMediaSource::TYPE,
            static fn (Model $model): array => $model->getAttribute('file_path') !== null || $model->wasChanged('file_path') ? [(string) $model->getKey()] : [],
        );

        TreasuryVoucherModel::saved($observer->saved(...));
        TreasuryVoucherModel::deleted($observer->deleted(...));
    }

    /**
     * What the ZIP of the vouchers of a grant is made of. A deletion made with a query is told by the
     * history, and what «Quitar un nombre» writes tells it itself.
     */
    private function watchVoucherArchives(): void
    {
        $changed = static function (): void {
            app(VoucherArchiveWatch::class)->changed();
        };

        foreach ([TreasuryVoucherModel::class, TreasuryEntryModel::class, TreasuryGrantShareModel::class, TreasuryCategoryModel::class, TreasuryChangeModel::class] as $model) {
            $model::saved($changed);
            $model::deleted($changed);
        }
    }
}
