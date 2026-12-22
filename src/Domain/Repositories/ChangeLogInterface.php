<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\ValueObjects\FieldChange;

/**
 * The history of the treasury. It only grows: nothing in it is edited or deleted.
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
