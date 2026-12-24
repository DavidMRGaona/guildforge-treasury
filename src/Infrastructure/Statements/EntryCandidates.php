<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use App\Domain\Payments\PaymentMethod;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;

/**
 * The entries that may be what some lines of the bank say: of their account and amount, and of no
 * other line. A correction, and what one undoes whole, are no movement of the bank: never suggested.
 */
final readonly class EntryCandidates
{
    /** Values in one query: SQLite takes a limited number */
    private const int CHUNK = 500;

    /**
     * @param  array<string, list<EntryCandidate>>  $byPlace  by account and amount
     */
    private function __construct(private array $byPlace) {}

    /**
     * @param  Collection<int, TreasuryStatementLineModel>  $lines
     * @param  int  $days  at most between a line and an entry
     */
    public static function of(Collection $lines, int $days): self
    {
        $byPlace = [];

        foreach ($lines->groupBy('account_id') as $accountId => $ofAccount) {
            $written = $ofAccount->map(static fn (TreasuryStatementLineModel $line): string => $line->occurred_on->format('Y-m-d'));
            $from = new DateTimeImmutable((string) $written->min())->modify("-{$days} days");
            $to = new DateTimeImmutable((string) $written->max())->modify("+{$days} days");

            foreach ($ofAccount->pluck('amount_cents')->unique()->chunk(self::CHUNK) as $amounts) {
                foreach (['account_id' => 1, 'to_account_id' => -1] as $column => $sign) {
                    $entries = self::free((string) $accountId, $column)
                        ->whereIn('effect_cents', $amounts->map(static fn (int $cents): int => $sign * $cents)->all())
                        ->whereNull('reverses_entry_id')
                        ->whereDate('occurred_on', '>=', $from->format('Y-m-d'))
                        ->whereDate('occurred_on', '<=', $to->format('Y-m-d'))
                        ->withSum('reversals as undone_cents', 'amount_cents')
                        ->with('payment')
                        ->get();

                    foreach ($entries as $entry) {
                        if ((int) $entry->getAttribute('undone_cents') < $entry->amount_cents) {
                            $candidate = self::seenFrom((string) $accountId, $entry, $sign);
                            $byPlace[$candidate->accountId.'|'.$candidate->cents][] = $candidate;
                        }
                    }
                }
            }
        }

        return new self($byPlace);
    }

    /**
     * Those no line of an account goes with, by where the account is in them
     *
     * @param  'account_id'|'to_account_id'  $column
     * @return Builder<TreasuryEntryModel>
     */
    public static function free(string $accountId, string $column, ?string $exceptLineId = null): Builder
    {
        return TreasuryEntryModel::query()
            ->where($column, $accountId)
            ->whereNotExists(TreasuryStatementMatchModel::query()
                ->whereColumn('treasury_statement_matches.entry_id', 'treasury_entries.id')
                ->where('treasury_statement_matches.account_id', $accountId)
                ->when($exceptLineId !== null, static fn (Builder $matches): Builder => $matches->where('treasury_statement_matches.line_id', '!=', $exceptLineId)));
    }

    public static function seenFrom(string $accountId, TreasuryEntryModel $entry, int $sign): EntryCandidate
    {
        return new EntryCandidate(
            $entry->id,
            $accountId,
            $sign * $entry->effect_cents,
            new DateTimeImmutable($entry->occurred_on->format('Y-m-d')),
            $entry->concept,
            $entry->payment?->method === PaymentMethod::BankTransfer->value && $entry->payment->paid_on?->isSameDay($entry->occurred_on) === true,
        );
    }

    /**
     * @return list<EntryCandidate>
     */
    public function ofAll(): array
    {
        return array_merge(...array_values($this->byPlace));
    }

    /**
     * Those a line may be, the nearest first
     *
     * @return list<EntryCandidate>
     */
    public function near(TreasuryStatementLineModel $line, int $days): array
    {
        $on = new DateTimeImmutable($line->occurred_on->format('Y-m-d'));
        $near = array_values(array_filter(
            $this->byPlace[$line->account_id.'|'.$line->amount_cents] ?? [],
            static fn (EntryCandidate $candidate): bool => $candidate->daysFrom($on) <= $days,
        ));
        usort($near, static fn (EntryCandidate $one, EntryCandidate $other): int => [$one->daysFrom($on), $one->entryId] <=> [$other->daysFrom($on), $other->entryId]);

        return $near;
    }
}
