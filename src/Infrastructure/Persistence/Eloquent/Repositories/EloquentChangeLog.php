<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;

final readonly class EloquentChangeLog implements ChangeLogInterface
{
    public function add(ChangeSubject $subject, string $subjectId, ChangeAction $action, array $changes, ?string $actorId): void
    {
        TreasuryChangeModel::query()->create([
            'subject_type' => $subject->value,
            'subject_id' => $subjectId,
            'action' => $action->value,
            'changes' => array_map(static fn (FieldChange $change): array => [
                'field' => $change->field,
                'name' => $change->name,
                'from' => $change->from,
                'to' => $change->to,
            ], $changes),
            'actor_id' => $actorId,
        ]);
    }
}
