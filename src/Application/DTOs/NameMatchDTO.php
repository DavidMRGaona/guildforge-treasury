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
     * @param  bool  $isUnreadable  it could not be looked into, so nobody knows whether it says the name
     */
    public function __construct(
        public TextPlace $place,
        public string $recordId,
        #[\SensitiveParameter] public string $text,
        public array $path = [],
        public bool $isUnreadable = false,
    ) {}

    /**
     * What tells it from the others, and from itself once it says something else
     */
    public function key(): string
    {
        return hash('sha256', serialize([$this->place->value, $this->recordId, $this->path, $this->text]));
    }
}
