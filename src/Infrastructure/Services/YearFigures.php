<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

/**
 * What counts in the result of a year while it is worked out, in cents, income above zero and
 * expenses below: by category, and by activity and category
 *
 * @internal
 */
final class YearFigures
{
    /** @var array<string, array{int, int}> what the ledger says and what is adjusted, by category */
    private array $categories = [];

    /** @var array<string, array<string, int>> by activity and category */
    private array $activities = [];

    public function book(string $categoryId, ?string $activityId, int $cents): void
    {
        $this->add($categoryId, $activityId, $cents, 0);
    }

    public function adjust(string $categoryId, ?string $activityId, int $cents): void
    {
        $this->add($categoryId, $activityId, 0, $cents);
    }

    /**
     * Those with something to say, though both cancel each other
     *
     * @return array<string, array{int, int}>
     */
    public function byCategory(): array
    {
        return array_filter($this->categories, static fn (array $figures): bool => $figures !== [0, 0]);
    }

    /**
     * @return array<string, array<string, int>>
     */
    public function byActivity(): array
    {
        return $this->activities;
    }

    private function add(string $categoryId, ?string $activityId, int $book, int $adjustment): void
    {
        [$before, $adjusted] = $this->categories[$categoryId] ?? [0, 0];
        $this->categories[$categoryId] = [$before + $book, $adjusted + $adjustment];

        if ($activityId !== null) {
            $this->activities[$activityId][$categoryId] = ($this->activities[$activityId][$categoryId] ?? 0) + $book + $adjustment;
        }
    }
}
