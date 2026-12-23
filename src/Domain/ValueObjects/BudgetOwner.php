<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

/**
 * What a budget is of: a fiscal year or an activity
 */
final readonly class BudgetOwner
{
    private function __construct(
        public ?string $fiscalYearId,
        public ?string $activityId,
    ) {}

    public static function fiscalYear(string $id): self
    {
        return new self($id, null);
    }

    public static function activity(string $id): self
    {
        return new self(null, $id);
    }

    public function id(): string
    {
        return $this->fiscalYearId ?? (string) $this->activityId;
    }
}
