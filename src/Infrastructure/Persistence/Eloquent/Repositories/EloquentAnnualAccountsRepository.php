<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateMalformedStringException;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use JsonException;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\Repositories\AnnualAccountsRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use UnexpectedValueException;
use ValueError;

/**
 * Written with the treasury locked, inside a transaction
 */
final readonly class EloquentAnnualAccountsRepository implements AnnualAccountsRepositoryInterface
{
    public function of(string $fiscalYearId): AnnualAccounts
    {
        try {
            return AnnualAccounts::fromJson($this->row($fiscalYearId)->figures ?? '');
        } catch (JsonException|UnexpectedValueException|DateMalformedStringException|ValueError $exception) {
            Log::error('What a treasury fiscal year was closed with cannot be read', ['fiscal_year_id' => $fiscalYearId, 'exception' => $exception::class]);

            throw AnnualAccountsUnavailableException::ofYear($fiscalYearId);
        }
    }

    public function reportOf(string $fiscalYearId): AnnualReport
    {
        $row = $this->row($fiscalYearId);

        return $row instanceof TreasuryAnnualAccountsModel
            ? new AnnualReport($row->report, $row->inventory_cents === null ? null : Money::fromCents($row->inventory_cents), $row->inventory_reference)
            : new AnnualReport;
    }

    public function saveReport(string $fiscalYearId, AnnualReport $report): void
    {
        $this->write($fiscalYearId, [
            'report' => $report->text,
            'inventory_cents' => $report->inventoryValue?->cents,
            'inventory_reference' => $report->inventoryReference,
        ]);
    }

    public function close(string $fiscalYearId, AnnualAccounts $accounts, ?string $actorId): void
    {
        $this->write($fiscalYearId, ['figures' => $accounts->toJson(), 'closed_by' => $actorId, 'closed_at' => now()]);
    }

    public function reopen(string $fiscalYearId): void
    {
        $this->write($fiscalYearId, ['figures' => null, 'closed_by' => null, 'closed_at' => null, 'names_removed_at' => null]);
    }

    public function approve(string $fiscalYearId, DateTimeImmutable $assemblyOn, string $minutes, ?string $actorId): void
    {
        $this->write($fiscalYearId, ['assembly_on' => $assemblyOn->format('Y-m-d'), 'minutes' => $minutes, 'approved_by' => $actorId, 'approved_at' => now()]);
    }

    public function anyWithGrant(string $grantId): bool
    {
        // An id is of nothing else, so there is no need to read them
        return TreasuryAnnualAccountsModel::query()->whereNotNull('figures')->where('figures', 'like', '%"grant_id":"'.$grantId.'"%')->exists();
    }

    public function forget(string $fiscalYearId): void
    {
        TreasuryAnnualAccountsModel::query()->where('fiscal_year_id', $fiscalYearId)->delete();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function write(string $fiscalYearId, array $values): void
    {
        ($this->row($fiscalYearId) ?? new TreasuryAnnualAccountsModel(['fiscal_year_id' => $fiscalYearId]))->fill($values)->save();
    }

    private function row(string $fiscalYearId): ?TreasuryAnnualAccountsModel
    {
        return TreasuryAnnualAccountsModel::query()->where('fiscal_year_id', $fiscalYearId)->first();
    }
}
