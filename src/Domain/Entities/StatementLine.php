<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * A movement the bank says there was in an account. It never changes: what changes is what is done
 * with it.
 */
final class StatementLine
{
    public const int NOTE_MAX_LENGTH = 200;

    /**
     * @param  Money  $amount  below zero when money went out
     * @param  string|null  $text  what the bank wrote; null once it is forgotten
     */
    public function __construct(
        public readonly string $id,
        public readonly string $importId,
        public readonly string $accountId,
        public readonly DateTimeImmutable $on,
        public readonly Money $amount,
        public readonly ?string $text,
        public private(set) ?DiscardReason $discardReason = null,
        public private(set) ?string $discardNote = null,
        public private(set) ?string $discardedBy = null,
        public private(set) ?DateTimeImmutable $discardedAt = null,
        /** Somebody undid its match: it is never matched by itself again */
        public private(set) bool $isLoose = false,
        /** It may be another one again: never matched by itself either */
        public readonly bool $isDoubtful = false,
    ) {}

    public function isDiscarded(): bool
    {
        return $this->discardReason instanceof DiscardReason;
    }

    /**
     * @throws InvalidArgumentException when another reason is not said, or its note is too long
     */
    public function discard(DiscardReason $reason, ?string $note, ?string $actorId, DateTimeImmutable $now): void
    {
        $note = CatalogueName::normalise((string) $note);

        if (($reason === DiscardReason::Other && $note === '') || mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            throw new InvalidArgumentException('A line is discarded saying why, briefly');
        }

        $this->discardReason = $reason;
        $this->discardNote = $note === '' ? null : $note;
        $this->discardedBy = $actorId;
        $this->discardedAt = $now;
    }

    public function loosen(): void
    {
        $this->isLoose = true;
    }

    public function recover(): void
    {
        $this->discardReason = null;
        $this->discardNote = null;
        $this->discardedBy = null;
        $this->discardedAt = null;
    }
}
