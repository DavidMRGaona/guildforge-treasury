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
        return $this->change($ids, function (StatementLine $line) use ($reason, $note, $actorId): bool {
            if ($line->isDiscarded() || $this->matches->isSettled($line->id)) {
                return false;
            }

            // Of a payment that changed since, which adds up to it no more
            $this->release->release($line, [], $actorId);
            $line->discard($reason, $note, $actorId, now()->toDateTimeImmutable());

            return true;
        });
    }

    public function recover(array $ids): int
    {
        return $this->change($ids, static function (StatementLine $line): bool {
            if (! $line->isDiscarded()) {
                return false;
            }

            $line->recover();

            return true;
        });
    }

    public function forgetTexts(): int
    {
        return DB::transaction(function (): int {
            $this->lock->share();
            $forgotten = 0;

            foreach (TreasuryFiscalYearModel::query()->where('status', FiscalYearStatus::Approved->value)->get() as $year) {
                $forgotten += TreasuryStatementLineModel::query()
                    ->whereNotNull('text')
                    ->whereDate('occurred_on', '>=', $year->starts_on->format('Y-m-d'))
                    ->whereDate('occurred_on', '<=', $year->ends_on->format('Y-m-d'))
                    ->where(static fn (Builder $done): Builder => $done
                        ->whereNotNull('discard_reason')
                        ->orWhere('amount_cents', TreasuryStatementLineModel::matchedCents()))
                    ->update(['text' => null]);
            }

            return $forgotten;
        });
    }

    /**
     * @param  list<string>  $ids
     * @param  Closure(StatementLine): bool  $change  whether it did anything
     */
    private function change(array $ids, Closure $change): int
    {
        return DB::transaction(function () use ($ids, $change): int {
            $this->lock->share();
            // Always in the same order, so two people with the same ones never wait for each other
            sort($ids);
            $changed = 0;

            foreach ($ids as $id) {
                $line = $this->statements->lockLine($id);

                if ($line instanceof StatementLine && $change($line)) {
                    $this->statements->saveLine($line);
                    $changed++;
                }
            }

            return $changed;
        });
    }
}
