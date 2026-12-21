<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * The name of a treasury account or of a category: without surrounding spaces, never blank, at
 * most MAX_LENGTH characters. Two names are the same when they differ only in capitals.
 */
final readonly class CatalogueName
{
    public const int MAX_LENGTH = 80;

    private function __construct(public string $value) {}

    /**
     * @throws InvalidArgumentException when the name is blank or too long
     */
    public static function fromString(string $name): self
    {
        $name = self::normalise($name);

        if ($name === '') {
            throw new InvalidArgumentException('A name cannot be blank');
        }

        if (mb_strlen($name) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A name has at most '.self::MAX_LENGTH.' characters');
        }

        return new self($name);
    }

    /**
     * The text as it is stored: without spaces (any Unicode space) at either end
     */
    public static function normalise(string $text): string
    {
        return (string) preg_replace('/^\s+|\s+$/u', '', $text);
    }

    /**
     * What two names are compared by: lower case, as Unicode understands it
     */
    public function comparisonKey(): string
    {
        return mb_strtolower($this->value);
    }

    public function sameAs(self $other): bool
    {
        return $this->comparisonKey() === $other->comparisonKey();
    }
}
