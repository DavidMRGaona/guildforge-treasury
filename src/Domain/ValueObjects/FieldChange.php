<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

/**
 * What one field said before and after a change, as text: cents for an amount, Y-m-d for a day,
 * the value of the choice for a choice. Null is nothing.
 */
final readonly class FieldChange
{
    /**
     * @param  string|null  $name  which one it is of, when there are several (an account, a loan…)
     */
    public function __construct(
        public string $field,
        public ?string $from,
        public ?string $to,
        public ?string $name = null,
    ) {}

    /**
     * Of one thing for another, told by name: another of the same name is a change too
     *
     * @param  string|null  $fromId  the one there was
     * @param  string|null  $toId  the one there is
     * @param  array<string, string>  $names  by id
     */
    public static function ofOne(string $field, ?string $fromId, ?string $toId, array $names): self
    {
        $told = ToldApart::names(array_values(array_filter([$fromId, $toId], is_string(...))), $names);

        return new self($field, $told[(string) $fromId] ?? null, $told[(string) $toId] ?? null);
    }

    /**
     * Only those that say something different after
     *
     * @param  list<self>  $changes
     * @return list<self>
     */
    public static function real(array $changes): array
    {
        return array_values(array_filter($changes, static fn (self $change): bool => $change->from !== $change->to));
    }
}
