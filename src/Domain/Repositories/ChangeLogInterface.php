<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\ValueObjects\FieldChange;

/**
 * The history of the treasury. Nothing in it is edited, but for a name somebody asked to take out
 * (NameRemovalInterface), and the old is deleted every night (HistoryRetentionInterface).
 */
interface ChangeLogInterface
{
    /**
     * Called inside the transaction of the change, so both are kept or neither is
     *
     * @param  list<FieldChange>  $changes
     */
    public function add(ChangeSubject $subject, string $subjectId, ChangeAction $action, array $changes, ?string $actorId): void;
}
