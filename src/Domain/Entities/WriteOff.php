<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What was pending and is given up, in the year it is given up in. It moves no money.
 */
final readonly class WriteOff
{
    public const int REASON_MAX_LENGTH = 1000;

    public string $reason;

    /**
     * @throws InvalidArgumentException when it is of nothing, or does not say why
     */
    public function __construct(
        public string $id,
        public string $pendingId,
        public string $fiscalYearId,
        public string $categoryId,
        public Money $amount,
        string $reason,
        public ?string $createdBy = null,
    ) {
        $this->reason = CatalogueName::normalise($reason);

        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('What is given up is above zero');
        }

        if ($this->reason === '' || mb_strlen($this->reason) > self::REASON_MAX_LENGTH) {
            throw new InvalidArgumentException('What is given up says why');
        }
    }
}
