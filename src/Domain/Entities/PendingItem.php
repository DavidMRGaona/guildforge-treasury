<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Pending;

/**
 * Something not yet collected or paid, as part of a fiscal year. One of the opening came from before
 * and counts in no result. One left when a year ended counts in that year, in its category, and never
 * again when it is settled.
 */
final readonly class PendingItem
{
    public string $id;

    public PendingDirection $direction;

    public string $concept;

    public Money $amount;

    /**
     * @param  Pending  $pending  with its id
     * @param  string|null  $categoryId  what it counts as; always for one of a closing, never for one of the opening
     * @param  string|null  $activityId  what it was for
     * @param  string|null  $grantId  the grant that pays for what a closing leaves to be paid, or the one what the
     *                                opening had to be collected is money of
     *
     * @throws InvalidArgumentException when something in it does not go with where it comes from
     */
    public function __construct(
        Pending $pending,
        public string $fiscalYearId,
        public PendingOrigin $origin,
        public ?string $categoryId = null,
        public ?string $activityId = null,
        public ?string $grantId = null,
    ) {
        $isOfClosing = $origin === PendingOrigin::Closing;

        if ($isOfClosing !== ($categoryId !== null) || (! $isOfClosing && $activityId !== null)) {
            throw new InvalidArgumentException('What a closing leaves, and only that, says what it counts as');
        }

        // What is still to come of a grant granted since is worked out from its shares, never left pending
        if ($grantId !== null && $pending->direction !== ($isOfClosing ? PendingDirection::Payable : PendingDirection::Receivable)) {
            throw new InvalidArgumentException('A grant pays for what is to be paid, or is what the opening had to be collected');
        }

        $this->id = $pending->id ?? throw new InvalidArgumentException('It has an id');
        $this->direction = $pending->direction;
        $this->concept = $pending->concept;
        $this->amount = $pending->amount;
    }

    /**
     * What tells whether somebody changed it since it was read
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([$this->direction->value, $this->concept, $this->amount->cents, $this->categoryId, $this->activityId, $this->grantId]));
    }

    /**
     * What changes from this one to another; to none when it is deleted
     *
     * @param  array<string, string>  $names  of categories, activities and grants, by id
     * @return list<FieldChange>
     */
    public function changesTo(?self $after, array $names): array
    {
        $name = static fn (?string $id): ?string => $id === null ? null : $names[$id] ?? null;

        return FieldChange::real([
            new FieldChange('pending_kind', $this->direction->value, $after?->direction->value),
            new FieldChange('concept', $this->concept, $after?->concept),
            new FieldChange('amount', (string) $this->amount->cents, $after instanceof self ? (string) $after->amount->cents : null),
            new FieldChange('category', $name($this->categoryId), $name($after?->categoryId)),
            new FieldChange('activity', $name($this->activityId), $name($after?->activityId)),
            new FieldChange('grant', $name($this->grantId), $name($after?->grantId)),
        ]);
    }
}
