<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\PendingDirection;

/**
 * Something not yet collected or not yet paid
 */
final readonly class Pending
{
    public const int CONCEPT_MAX_LENGTH = 200;

    public string $concept;

    /**
     * @param  string|null  $id  null while it is not stored
     *
     * @throws InvalidArgumentException when the concept is blank or too long, or the amount is not
     *                                  above zero or is past the cap
     */
    public function __construct(
        public ?string $id,
        public PendingDirection $direction,
        string $concept,
        public Money $amount,
    ) {
        $this->concept = CatalogueName::normalise($concept);

        if ($this->concept === '' || mb_strlen($this->concept) > self::CONCEPT_MAX_LENGTH) {
            throw new InvalidArgumentException('A concept has 1 to '.self::CONCEPT_MAX_LENGTH.' characters');
        }

        if (! $amount->isPositive() || ! $amount->isWithinCap()) {
            throw new InvalidArgumentException('What is pending is above zero and up to the cap');
        }
    }
}
