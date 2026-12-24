<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\StatementImport;
use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\StatementFormat;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\KnownStatementLine;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLayoutModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use RuntimeException;

final readonly class EloquentStatementRepository implements StatementRepositoryInterface
{
    /** Lines written in one statement: SQLite takes a limited number of values */
    private const int CHUNK = 500;

    public function knownBetween(string $accountId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return array_values(TreasuryStatementLineModel::query()
            ->where('account_id', $accountId)
            ->whereDate('occurred_on', '>=', $from->format('Y-m-d'))
            ->whereDate('occurred_on', '<=', $to->format('Y-m-d'))
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'occurred_on', 'amount_cents', 'text_key', 'balance_cents'])
            ->map(static fn (object $line): KnownStatementLine => new KnownStatementLine(
                (string) $line->id,
                // SQLite keeps a time beside the day
                substr((string) $line->occurred_on, 0, 10),
                (int) $line->amount_cents,
                (string) $line->text_key,
                $line->balance_cents === null ? null : (int) $line->balance_cents,
            ))
            ->all());
    }

    public function add(StatementImport $import, array $lines): void
    {
        (new TreasuryStatementImportModel)->forceFill(['id' => $import->id])->fill([
            'account_id' => $import->accountId,
            'format' => $import->format->value,
            'from_on' => $import->from->format('Y-m-d'),
            'to_on' => $import->to->format('Y-m-d'),
            'opening_cents' => $import->opening?->cents,
            'closing_cents' => $import->closing?->cents,
            'imported_by' => $import->importedBy,
        ])->save();

        $rows = [];

        foreach ($lines as $position => $line) {
            $move = $line['move'];
            // Filled by the model, so days and instants are written as everywhere else
            $rows[] = (new TreasuryStatementLineModel)->forceFill(['id' => Str::uuid7()->toString()])->fill([
                'import_id' => $import->id,
                'account_id' => $import->accountId,
                'position' => $position,
                'occurred_on' => $move->on->format('Y-m-d'),
                'value_on' => $move->valueOn?->format('Y-m-d'),
                'amount_cents' => $move->amount->cents,
                'balance_cents' => $move->balance?->cents,
                'text' => $move->text === '' ? null : $move->text,
                'text_key' => $line['textKey'],
                'repeats_line_id' => $line['repeatsId'],
            ])->forceFill(['created_at' => now(), 'updated_at' => now()])->getAttributes();
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $state = $this->insert($chunk);

            // Never with the fault of the database as the previous one: its message holds every value, what
            // the bank wrote included, and the log writes the previous ones too. Thrown out of the catch, so
            // no tool chains it by itself.
            if ($state !== null) {
                throw new RuntimeException('The lines of a bank statement cannot be stored: SQLSTATE '.$state);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return string|null the SQLSTATE of what went wrong
     */
    private function insert(array $rows): ?string
    {
        try {
            TreasuryStatementLineModel::query()->insert($rows);
        } catch (QueryException $fault) {
            return (string) $fault->getCode();
        }

        return null;
    }

    public function lockImport(string $id): ?StatementImport
    {
        return $this->toImport(TreasuryStatementImportModel::query()->lockForUpdate()->find($id));
    }

    public function findImport(string $id): ?StatementImport
    {
        return $this->toImport(TreasuryStatementImportModel::query()->find($id));
    }

    public function anyAcross(string $accountId, DateTimeImmutable $day): bool
    {
        return TreasuryStatementImportModel::query()
            ->where('account_id', $accountId)
            ->whereDate('from_on', '<', $day->format('Y-m-d'))
            ->whereDate('to_on', '>=', $day->format('Y-m-d'))
            ->exists();
    }

    public function daysOf(string $importId): array
    {
        return array_values(TreasuryStatementLineModel::query()
            ->where('import_id', $importId)
            ->distinct()
            ->orderBy('occurred_on')
            ->get(['occurred_on'])
            ->map(static fn (TreasuryStatementLineModel $line): DateTimeImmutable => new DateTimeImmutable($line->occurred_on->format('Y-m-d')))
            ->all());
    }

    public function stateOf(string $importId): string
    {
        return hash('sha256', serialize(TreasuryStatementLineModel::query()
            ->where('import_id', $importId)
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'discard_reason', 'discard_note'])
            ->map(static fn (object $line): array => [$line->id, $line->discard_reason, $line->discard_note])
            ->all()));
    }

    public function repeatedIn(string $importId): array
    {
        return array_values(TreasuryStatementLineModel::query()
            ->where('import_id', '!=', $importId)
            ->where('discard_reason', DiscardReason::Repeated->value)
            ->whereIn('repeats_line_id', TreasuryStatementLineModel::query()->select('id')->where('import_id', $importId))
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }

    public function lastEndingBefore(string $accountId, DateTimeImmutable $day): ?StatementImport
    {
        return $this->toImport(TreasuryStatementImportModel::query()
            ->where('account_id', $accountId)
            ->whereDate('to_on', '<', $day->format('Y-m-d'))
            ->whereNotNull('closing_cents')
            ->orderByDesc('to_on')
            ->orderByDesc('id')
            ->first());
    }

    public function countsOf(string $importId): array
    {
        $lines = TreasuryStatementLineModel::query()->where('import_id', $importId);

        return ['lines' => (clone $lines)->count(), 'discarded' => $lines->whereNotNull('discard_reason')->count()];
    }

    public function matchedDaysOf(string $importId): array
    {
        return array_values(TreasuryStatementLineModel::query()
            ->where('import_id', $importId)
            ->whereHas('matches')
            ->distinct()
            ->orderBy('occurred_on')
            ->get(['occurred_on'])
            ->map(static fn (TreasuryStatementLineModel $line): DateTimeImmutable => new DateTimeImmutable($line->occurred_on->format('Y-m-d')))
            ->all());
    }

    public function deleteImport(string $id): void
    {
        TreasuryStatementLineModel::query()->where('import_id', $id)->delete();
        TreasuryStatementImportModel::query()->whereKey($id)->delete();
    }

    public function lockLines(array $ids): array
    {
        return array_values(TreasuryStatementLineModel::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->map($this->toLine(...))->all());
    }

    public function lockLine(string $id): ?StatementLine
    {
        return $this->lockLines([$id])[0] ?? null;
    }

    public function findLine(string $id): ?StatementLine
    {
        $line = TreasuryStatementLineModel::query()->find($id);

        return $line instanceof TreasuryStatementLineModel ? $this->toLine($line) : null;
    }

    private function toLine(TreasuryStatementLineModel $line): StatementLine
    {
        return new StatementLine(
            id: $line->id,
            importId: $line->import_id,
            accountId: $line->account_id,
            on: new DateTimeImmutable($line->occurred_on->format('Y-m-d')),
            amount: Money::fromCents($line->amount_cents),
            text: $line->text,
            discardReason: $line->discard_reason === null ? null : DiscardReason::from($line->discard_reason),
            discardNote: $line->discard_note,
            discardedBy: $line->discarded_by,
            discardedAt: $line->discarded_at === null ? null : DateTimeImmutable::createFromInterface($line->discarded_at)->setTimezone(new DateTimeZone('UTC')),
            isLoose: $line->is_loose,
            isDoubtful: $line->repeats_line_id !== null,
        );
    }

    public function saveLine(StatementLine $line): void
    {
        // Cast as the model stores them, without reading it again
        $changed = (new TreasuryStatementLineModel)->fill([
            'discard_reason' => $line->discardReason?->value,
            'discard_note' => $line->discardNote,
            'discarded_by' => $line->discardedBy,
            'discarded_at' => $line->discardedAt,
            'is_loose' => $line->isLoose,
        ])->getAttributes();

        TreasuryStatementLineModel::query()->whereKey($line->id)->update($changed);
    }

    public function anyOfAccount(string $accountId): bool
    {
        return TreasuryStatementImportModel::query()->where('account_id', $accountId)->exists();
    }

    public function columnsOf(string $accountId): ?StatementColumns
    {
        try {
            return StatementColumns::fromArray(TreasuryStatementLayoutModel::query()->find($accountId)->columns ?? []);
        } catch (InvalidArgumentException) {
            // None yet, or one a later version wrote: they are chosen again
            return null;
        }
    }

    public function saveColumns(string $accountId, StatementColumns $columns): void
    {
        TreasuryStatementLayoutModel::query()->updateOrCreate(['account_id' => $accountId], ['columns' => $columns->toArray()]);
    }

    private function toImport(?TreasuryStatementImportModel $import): ?StatementImport
    {
        return $import instanceof TreasuryStatementImportModel ? new StatementImport(
            id: $import->id,
            accountId: $import->account_id,
            format: StatementFormat::from($import->format),
            from: new DateTimeImmutable($import->from_on->format('Y-m-d')),
            to: new DateTimeImmutable($import->to_on->format('Y-m-d')),
            opening: $import->opening_cents === null ? null : Money::fromCents($import->opening_cents),
            closing: $import->closing_cents === null ? null : Money::fromCents($import->closing_cents),
            importedBy: $import->imported_by,
        ) : null;
    }
}
