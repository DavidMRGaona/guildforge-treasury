<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryWriteOffModel;

/**
 * What an account did in the treasury (treasury#13): only its id is kept, next to what it did, so
 * erasing changes nothing here. The core anonymizes the account, whose name is read when shown, and
 * the accounts of the association stay as the general assembly approved them.
 *
 * It tells how many things of each kind and when, never what they say: a concept, a note or an amount
 * may be about somebody else.
 */
final readonly class ActionsPersonalDataSource implements PersonalDataSourceInterface
{
    public const string KEY = 'treasury.actions';

    private const string TEXTS = 'treasury::personal_data.actions.';

    /**
     * What was done => where it is, who did it and when
     *
     * @var array<string, array{class-string<Model>, string, string}>
     */
    public const array KINDS = [
        'entries_added' => [TreasuryEntryModel::class, 'created_by', 'created_at'],
        'pendings_given_up' => [TreasuryWriteOffModel::class, 'created_by', 'created_at'],
        'years_opened' => [TreasuryFiscalYearModel::class, 'opened_by', 'created_at'],
        'budgets_decided' => [TreasuryBudgetModel::class, 'decided_by', 'decided_at'],
        'balances_checked' => [TreasuryBalanceCheckModel::class, 'checked_by', 'created_at'],
        'years_closed' => [TreasuryAnnualAccountsModel::class, 'closed_by', 'closed_at'],
        'years_approved' => [TreasuryAnnualAccountsModel::class, 'approved_by', 'approved_at'],
        'payments_activated' => [TreasuryPaymentSourceModel::class, 'activated_by', 'created_at'],
        'statements_imported' => [TreasuryStatementImportModel::class, 'imported_by', 'created_at'],
        'lines_discarded' => [TreasuryStatementLineModel::class, 'discarded_by', 'discarded_at'],
        'lines_matched' => [TreasuryStatementMatchModel::class, 'matched_by', 'created_at'],
        'changes_made' => [TreasuryChangeModel::class, 'actor_id', 'created_at'],
    ];

    /** Kept in the history alone: who had made a check that was deleted */
    private const string DELETED_CHECKS = 'deleted_checks';

    public function __construct(private TimezoneServiceInterface $timezones) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __(self::TEXTS.'label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(__(self::TEXTS.'category'), __(self::TEXTS.'purpose'), PersonalDataLegalBasis::LegitimateInterests)];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();

        if ($userId === null) {
            return PersonalDataExportDTO::nothing();
        }

        $data = [];
        $years = [];

        foreach ([...array_keys(self::KINDS), self::DELETED_CHECKS] as $kind) {
            foreach ($this->daysOf($kind, $userId) as $at) {
                $data[$kind][] = $this->timezones->iso($at);
                $year = $at instanceof DateTimeImmutable ? $this->timezones->format($at, 'Y') : '';
                $years[$year][$kind] = ($years[$year][$kind] ?? 0) + 1;
            }
        }

        if ($data === []) {
            return PersonalDataExportDTO::nothing();
        }

        ksort($years);

        return new PersonalDataExportDTO($data, array_map($this->record(...), array_map(strval(...), array_keys($years)), $years));
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        return $this->exportFor($subject)->isEmpty() ? PersonalDataErasureDTO::erased() : PersonalDataErasureDTO::anonymized();
    }

    /**
     * When each one was done, oldest first
     *
     * @return iterable<DateTimeImmutable|null>
     */
    private function daysOf(string $kind, string $userId): iterable
    {
        if ($kind === self::DELETED_CHECKS) {
            return $this->deletedChecksOf($userId);
        }

        [$model, $who, $when] = self::KINDS[$kind];

        return $model::query()->where($who, $userId)->orderBy($when)->get([$when])
            ->map(static fn (Model $row): ?DateTimeImmutable => $row->getAttribute($when)?->toDateTimeImmutable());
    }

    /**
     * @return iterable<DateTimeImmutable|null>
     */
    private function deletedChecksOf(string $userId): iterable
    {
        $changes = TreasuryChangeModel::query()
            ->where('subject_type', ChangeSubject::BalanceCheck->value)
            // An id is inside a stored list, which no foreign key reaches
            ->whereRaw('CAST(changes AS TEXT) LIKE ?', ['%'.$userId.'%'])
            ->orderBy('created_at')
            ->get(['changes']);

        foreach ($changes as $change) {
            $said = array_column($change->changes, 'from', 'field');

            if (($said['checked_by'] ?? null) === $userId) {
                yield isset($said['checked_at']) ? new DateTimeImmutable($said['checked_at']) : null;
            }
        }
    }

    /**
     * @param  array<string, int>  $counts  by what was done
     */
    private function record(string $year, array $counts): PersonalDataRecordDTO
    {
        $fields = [];

        foreach ($counts as $kind => $count) {
            $fields[(string) __(self::TEXTS.'kinds.'.$kind)] = (string) $count;
        }

        return new PersonalDataRecordDTO($year === '' ? __(self::TEXTS.'no_date') : __(self::TEXTS.'year', ['year' => $year]), $fields);
    }
}
