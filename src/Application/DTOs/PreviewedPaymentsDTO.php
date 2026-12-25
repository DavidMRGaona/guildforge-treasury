<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Some of the payments a source would bring, which whoever brings them in is warned of
 */
final readonly class PreviewedPaymentsDTO
{
    /**
     * @param  FiscalYear|null  $year  the one they go to; none while there is none to take them
     */
    public function __construct(
        public int $count,
        public Money $total,
        public ?FiscalYear $year,
    ) {}

    /**
     * One more, in those there were, if any
     */
    public static function adding(?self $those, int $cents, ?FiscalYear $year): self
    {
        return new self(($those->count ?? 0) + 1, Money::fromCents(($those->total->cents ?? 0) + $cents), $year);
    }
}
