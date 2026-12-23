<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * A record of another part of the site (an event, a tournament…), by its type and id. Never its
 * title: that is read when shown, for whoever looks.
 */
final readonly class RecordLink
{
    /** What either column holds */
    public const int MAX_LENGTH = 100;

    /**
     * @throws InvalidArgumentException when either is missing or too long to be stored
     */
    public function __construct(
        public string $type,
        public string $id,
    ) {
        foreach ([$type, $id] as $part) {
            if (trim($part) === '' || mb_strlen($part) > self::MAX_LENGTH) {
                throw new InvalidArgumentException('A link says the type and the id of a record');
            }
        }
    }

    /**
     * "event/7", as the history keeps it: a type has no slash
     */
    public function toText(): string
    {
        return $this->type.'/'.$this->id;
    }

    /**
     * @throws InvalidArgumentException when it is not the text of a link
     */
    public static function fromText(string $text): self
    {
        return new self(...array_pad(explode('/', $text, 2), 2, ''));
    }

    public function sameAs(?self $other): bool
    {
        return $other instanceof self && $this->type === $other->type && $this->id === $other->id;
    }
}
