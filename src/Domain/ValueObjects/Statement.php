<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\StatementNotice;

/**
 * What the bank says of an account between two days
 */
final readonly class Statement
{
    /**
     * @param  list<StatementMove>  $moves  oldest first
     * @param  Money|null  $opening  at the end of the day before; null when it does not say it
     * @param  Money|null  $closing  after its last movement; null when it does not say it, or it does not follow
     * @param  list<StatementNotice>  $notices
     * @param  list<int>  $passedOver  the rows below the last movement that is read, which are not
     */
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public array $moves,
        public ?Money $opening = null,
        public ?Money $closing = null,
        public array $notices = [],
        public array $passedOver = [],
    ) {}
}
