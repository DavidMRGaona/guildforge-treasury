<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\TextPlace;

/**
 * A text of the treasury that says a name somebody looks for
 */
final readonly class NameMatchDTO
{
    /**
     * @param  list<int|string>  $path  where it is inside a stored list; empty for a column of its own
     */
    public function __construct(
        public TextPlace $place,
        public string $recordId,
        #[\SensitiveParameter] public string $text,
        public array $path = [],
    ) {}
}
