<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Domain\ValueObjects\SettledPending;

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
     * @param  string|null  $grantId  the grant that pays for what a closing leaves to be paid; of the opening, the one
     *                                it is money of: still to come, or come in and left without spending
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
        if ($grantId !== null && $isOfClosing && $pending->direction !== PendingDirection::Payable) {
            throw new InvalidArgumentException('A grant pays for what a closing leaves to be paid, and only that');
        }

        $this->id = $pending->id ?? throw new InvalidArgumentException('It has an id');
        $this->direction = $pending->direction;
        $this->concept = $pending->concept;
        $this->amount = $pending->amount;
    }

    /**
     * Whether it is money of a grant that was left without spending when the first year opened. It would
     * have to be given back, so only what is spent on it or given back of that grant settles it.
     */
    public function isLeftOfAGrant(): bool
    {
        return $this->origin === PendingOrigin::Opening && $this->direction === PendingDirection::Payable && $this->grantId !== null;
    }

    /**
     * What of an entry may settle it: all of it, or only the part that is of the grant it was left of. The
     * interest paid with what is given back was never pending, nor was what others pay for.
     */
    public function worthOf(Money $amount, GrantShareList $grants): Money
    {
        return $this->isLeftOfAGrant() ? $grants->byGrant()[(string) $this->grantId]->amount ?? Money::zero() : $amount;
    }

    /**
     * Whether an entry said that nothing was to be left, so it settles more than it is worth. One from before
     * this was said to be of a grant settled it with all it is.
     */
    public function isSettledWholeBy(Entry $entry): bool
    {
        $worth = $this->worthOf($entry->amount, $entry->grants);

        return $entry->settles instanceof SettledPending && $entry->settles->amount->cents > ($worth->isPositive() ? $worth : $entry->amount)->cents;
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
        return FieldChange::real([
            new FieldChange('pending_kind', $this->direction->value, $after?->direction->value),
            new FieldChange('concept', $this->concept, $after?->concept),
            new FieldChange('amount', (string) $this->amount->cents, $after instanceof self ? (string) $after->amount->cents : null),
            FieldChange::ofOne('category', $this->categoryId, $after?->categoryId, $names),
            FieldChange::ofOne('activity', $this->activityId, $after?->activityId, $names),
            FieldChange::ofOne('grant', $this->grantId, $after?->grantId, $names),
        ]);
    }
}
