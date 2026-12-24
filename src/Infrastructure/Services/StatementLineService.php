<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class StatementLineService implements StatementLineServiceInterface
{
    public function __construct(
        private StatementRepositoryInterface $statements,
        private TreasuryWriteLock $lock,
    ) {}

    public function discard(array $ids, DiscardReason $reason, ?string $note, ?string $actorId): int
    {
        return $this->change($ids, static function (StatementLine $line) use ($reason, $note, $actorId): bool {
            if ($line->isDiscarded()) {
                return false;
            }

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
