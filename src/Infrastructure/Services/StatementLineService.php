<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Repositories\StatementMatchRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class StatementLineService implements StatementLineServiceInterface
{
    public function __construct(
        private StatementRepositoryInterface $statements,
        private StatementMatchRepositoryInterface $matches,
        private StatementLineRelease $release,
        private TreasuryWriteLock $lock,
    ) {}

    public function discard(array $ids, DiscardReason $reason, ?string $note, ?string $actorId): int
    {
        return $this->change($ids, function (array $lines) use ($reason, $note, $actorId): array {
            $locked = array_map(static fn (StatementLine $line): string => $line->id, $lines);
            $settled = $this->matches->settledAmong($locked);
            $matched = $this->matches->matchedAmong($locked);
            $discarded = array_values(array_filter($lines, static fn (StatementLine $line): bool => ! $line->isDiscarded() && ! in_array($line->id, $settled, true)));

            foreach ($discarded as $line) {
                // Of a payment that changed since, which adds up to it no more
                if (in_array($line->id, $matched, true)) {
                    $this->release->release($line, [], $actorId);
                }

                $line->discard($reason, $note, $actorId, now()->toDateTimeImmutable());
            }

            return $discarded;
        });
    }

    public function recover(array $ids): int
    {
        return $this->change($ids, static function (array $lines): array {
            $recovered = array_values(array_filter($lines, static fn (StatementLine $line): bool => $line->isDiscarded()));

            foreach ($recovered as $line) {
                $line->recover();
            }

            return $recovered;
        });
    }

    public function forgetTexts(): int
    {
        return DB::transaction(function (): int {
            $this->lock->share();
            $approved = TreasuryFiscalYearModel::query()->where('status', FiscalYearStatus::Approved->value);
            $last = (clone $approved)->max('starts_on');
            $forgotten = 0;

            foreach ($approved->get() as $year) {
                $forgotten += TreasuryStatementLineModel::query()
                    ->whereNot(static fn (Builder $silent): Builder => $silent->whereNull('text')->whereNull('discard_note'))
                    ->whereDate('occurred_on', '>=', $year->starts_on->format('Y-m-d'))
                    ->whereDate('occurred_on', '<=', $year->ends_on->format('Y-m-d'))
                    ->where(static fn (Builder $done): Builder => $done
                        ->whereNotNull('discard_reason')
                        ->orWhere('amount_cents', TreasuryStatementLineModel::matchedCents())
                        // Those nobody has dealt with wait one more year: somebody may still have to look at them
                        ->orWhereDate('occurred_on', '<', substr((string) $last, 0, 10)))
                    ->update(['text' => null, 'discard_note' => null]);
            }

            return $forgotten;
        });
    }

    /**
     * @param  list<string>  $ids
     * @param  Closure(list<StatementLine>): list<StatementLine>  $change  those it did anything to
     */
    private function change(array $ids, Closure $change): int
    {
        return DB::transaction(function () use ($ids, $change): int {
            $this->lock->share();
            $changed = $change($this->statements->lockLines($ids));

            foreach ($changed as $line) {
                $this->statements->saveLine($line);
            }

            return count($changed);
        });
    }
}
