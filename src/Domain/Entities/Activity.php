<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\RecordLink;

/**
 * Something the association organizes (a conference, a tournament), that some income and expenses
 * are of. Its days only say when it is: money may come and go before and after, and in more than
 * one fiscal year. Archived, it stays as it is and takes nothing new until it is recovered.
 */
final readonly class Activity
{
    public const int DESCRIPTION_MAX_LENGTH = 1000;

    public ?string $description;

    /**
     * @throws InvalidArgumentException when the description is too long or it ends before it starts
     */
    public function __construct(
        public string $id,
        public CatalogueName $name,
        ?string $description = null,
        public ?DateTimeImmutable $startsOn = null,
        public ?DateTimeImmutable $endsOn = null,
        public ?RecordLink $link = null,
        public bool $isArchived = false,
    ) {
        $description = CatalogueName::normalise((string) $description);

        if (mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            throw new InvalidArgumentException('The description of an activity is longer than it may be');
        }

        if ($startsOn instanceof DateTimeImmutable && $endsOn instanceof DateTimeImmutable && $endsOn < $startsOn) {
            throw new InvalidArgumentException('An activity does not end before it starts');
        }

        $this->description = $description === '' ? null : $description;
    }

    /**
     * The same one, archived or recovered
     */
    public function withArchived(bool $isArchived): self
    {
        return new self($this->id, $this->name, $this->description, $this->startsOn, $this->endsOn, $this->link, $isArchived);
    }

    /**
     * What tells whether somebody changed it since it was read
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([
            $this->name->value, $this->description, $this->startsOn?->format('Y-m-d'), $this->endsOn?->format('Y-m-d'), $this->link?->toText(), $this->isArchived,
        ]));
    }

    /**
     * What changes from this activity to another; to none when it is deleted
     *
     * @return list<FieldChange>
     */
    public function changesTo(?self $after): array
    {
        return FieldChange::real([
            new FieldChange('activity_name', $this->name->value, $after?->name->value),
            new FieldChange('description', $this->description, $after?->description),
            new FieldChange('starts_on', $this->startsOn?->format('Y-m-d'), $after?->startsOn?->format('Y-m-d')),
            new FieldChange('ends_on', $this->endsOn?->format('Y-m-d'), $after?->endsOn?->format('Y-m-d')),
            new FieldChange('link', $this->link?->toText(), $after?->link?->toText()),
        ]);
    }
}
