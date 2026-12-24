<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\StatementMatchRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\FieldChange;

/**
 * The one way a line stops going with its entries while they stay: the history of each says so. For
 * whoever holds the line.
 */
final readonly class StatementLineRelease
{
    public function __construct(
        private StatementMatchRepositoryInterface $matches,
        private ChangeLogInterface $changes,
    ) {}

    /**
     * @param  list<string>  $staying  those it is about to go with again
     * @return list<string> the entries it went with
     */
    public function release(StatementLine $line, array $staying, ?string $actorId): array
    {
        $had = [];

        foreach ($this->matches->ofLine($line->id) as $match) {
            $had[] = $match->entryId;

            // One written from the line goes with it, and its history says that instead
            if (! $match->isEntered && ! in_array($match->entryId, $staying, true)) {
                $this->changes->add(ChangeSubject::Entry, $match->entryId, ChangeAction::Unmatched, [new FieldChange('statement_on', $line->on->format('Y-m-d'), null)], $actorId);
            }
        }

        $this->matches->deleteOfLine($line->id);

        return $had;
    }
}
