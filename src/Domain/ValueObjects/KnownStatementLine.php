<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

/**
 * What tells a line of a statement from another: of one imported already, or of a file
 */
final readonly class KnownStatementLine
{
    /**
     * @param  string  $day  as Y-m-d
     * @param  string  $textKey  the same for two texts that say the same
     * @param  int|null  $balanceCents  what was left after it, when the bank says it
     */
    public function __construct(
        public string $id,
        public string $day,
        public int $cents,
        public string $textKey,
        public ?int $balanceCents,
    ) {}
}
