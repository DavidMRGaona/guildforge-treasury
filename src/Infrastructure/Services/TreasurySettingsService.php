<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\SettingsRefusal;
use Modules\Treasury\Domain\Exceptions\SettingsRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Jobs\PassAllPaymentsJob;

/**
 * The settings in the row the core keeps for the module, written through the core's service so
 * the rest of it sees them, and read from the table: a cached copy could be the one from before
 * whoever held the lock changed it.
 */
final readonly class TreasurySettingsService implements TreasurySettingsInterface
{
    private const string MODULE = 'treasury';

    /** Where the core stores the settings saved in the panel for a module */
    private const string STORED_KEY = 'module_settings:'.self::MODULE;

    public function __construct(
        private SettingsServiceInterface $settings,
        private ModuleManagerServiceInterface $modules,
        private AccountRepositoryInterface $accounts,
        private FiscalYearRepositoryInterface $years,
        private TreasuryWriteLock $lock,
    ) {}

    public function current(): TreasurySettings
    {
        return TreasurySettings::fromStored($this->stored());
    }

    public function canChangeStartMonth(): bool
    {
        return ! $this->years->any();
    }

    public function save(TreasurySettings $settings, TreasurySettings $read): void
    {
        DB::transaction(function () use ($settings, $read): void {
            $this->lock->acquire();
            $refusal = $this->current()->equals($read) ? $this->refusal($settings) : SettingsRefusal::ChangedMeanwhile;

            if ($refusal instanceof SettingsRefusal) {
                throw SettingsRefusedException::because($refusal);
            }

            // Over what is stored, so keys this release does not know are kept
            $this->modules->updateSettings(new ModuleName(self::MODULE), [...$this->stored(), ...$settings->toStored()]);
            // Those that had no account to go to
            PassAllPaymentsJob::dispatch()->afterCommit();
        });
    }

    private function refusal(TreasurySettings $settings): ?SettingsRefusal
    {
        if (! $this->canChangeStartMonth() && $settings->startMonth->value !== $this->current()->startMonth->value) {
            return SettingsRefusal::StartMonthFixed;
        }

        $refusal = $settings->refusal();

        if ($refusal instanceof SettingsRefusal) {
            return $refusal;
        }

        $available = array_all($settings->accountIds(), function (string $id): bool {
            $account = $this->accounts->find($id);

            return $account instanceof Account && $account->isActive;
        });

        return $available ? null : SettingsRefusal::AccountUnavailable;
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $value = $this->settings->getStored(self::STORED_KEY);
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? array_filter($decoded, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
