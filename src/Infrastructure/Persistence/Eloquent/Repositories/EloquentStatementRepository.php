<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use DateTimeZone;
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
            TreasuryStatementLineModel::query()->insert($chunk);
        }
    }

    public function lockImport(string $id): ?StatementImport
    {
        return $this->toImport(TreasuryStatementImportModel::query()->lockForUpdate()->find($id));
    }

    public function findImport(string $id): ?StatementImport
    {
        return $this->toImport(TreasuryStatementImportModel::query()->find($id));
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

    public function lockLine(string $id): ?StatementLine
    {
        return $this->toLine(TreasuryStatementLineModel::query()->lockForUpdate()->find($id));
    }

    public function findLine(string $id): ?StatementLine
    {
        return $this->toLine(TreasuryStatementLineModel::query()->find($id));
    }

    private function toLine(?TreasuryStatementLineModel $line): ?StatementLine
    {
        return $line instanceof TreasuryStatementLineModel ? new StatementLine(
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
        ) : null;
    }

    public function saveLine(StatementLine $line): void
    {
        TreasuryStatementLineModel::query()->findOrFail($line->id)->fill([
            'discard_reason' => $line->discardReason?->value,
            'discard_note' => $line->discardNote,
            'discarded_by' => $line->discardedBy,
            'discarded_at' => $line->discardedAt,
            'is_loose' => $line->isLoose,
        ])->save();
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
