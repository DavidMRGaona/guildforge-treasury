<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

/**
 * What an activity has cost and brought, in the year and until then, against its own budget
 */
final readonly class ActivityOutcome
{
    /**
     * @param  string  $name  what it was called then
     */
    public function __construct(
        public string $activityId,
        public string $name,
        public BudgetOutcome $outcome,
    ) {}

    /**
     * Whether there has been anything of it in the year, or it only comes from earlier ones
     */
    public function isOfYear(): bool
    {
        return array_any($this->outcome->categories, static fn (PlannedCategory $category): bool => $category->inYear->cents !== 0);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['activity_id' => $this->activityId, 'name' => $this->name, 'outcome' => $this->outcome->toArray()];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self($data->text('activity_id'), $data->text('name'), BudgetOutcome::fromArray($data->part('outcome')));
    }
}
