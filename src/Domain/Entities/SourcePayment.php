<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\PaymentTerms;

/**
 * A payment another module received, as the ledger follows it. It says nothing of who paid: the
 * source tells that, each time, to whoever looks.
 */
final class SourcePayment
{
    public function __construct(
        public readonly string $id,
        public readonly string $sourceType,
        public readonly string $sourceId,
        public private(set) PaymentState $state = PaymentState::Unread,
        public private(set) ?WaitReason $waitsFor = null,
        /** What the ledger follows. While a change waits, still what it said before */
        public private(set) ?PaymentTerms $terms = null,
        /** The account its method gave it: another one in its entry is somebody's choice */
        public private(set) ?string $accountId = null,
        public private(set) ?DateTimeImmutable $unavailableSince = null,
        public private(set) ?DateTimeImmutable $keptAt = null,
        /** What its entry settled when it left the ledger, for when it is entered again */
        public private(set) ?string $settledPendingId = null,
        public private(set) bool $settledWhole = false,
        /** What its source says now, while a change of what the ledger follows waits */
        public private(set) ?Money $waitingAmount = null,
    ) {}

    public function isUnavailable(): bool
    {
        return $this->unavailableSince instanceof DateTimeImmutable;
    }

    /**
     * An entry says it now
     *
     * @param  string|null  $accountId  the one its method gave it
     */
    public function enter(PaymentTerms $terms, ?string $accountId): void
    {
        $this->terms = $terms;
        $this->accountId = $accountId;
        // Its entry says it from now on
        $this->settledPendingId = null;
        $this->settledWhole = false;
        $this->become(PaymentState::Entered);
    }

    /**
     * Its entry leaves the ledger, or is undone: what somebody said it settles is not lost with it
     */
    public function remember(Entry $entry): void
    {
        $this->settledPendingId = $entry->settles?->pendingId;
        $this->settledWhole = $entry->settlesForLess();
    }

    /**
     * Its source says something else, and its entry with it, or as it was when no figure of an
     * approved year changes
     */
    public function follow(PaymentTerms $terms): void
    {
        $this->terms = $terms;
        $this->become(PaymentState::Entered);
    }

    /**
     * Out of the ledger, with what it will say once it can
     */
    public function waitWith(PaymentTerms $terms, WaitReason $reason): void
    {
        $this->terms = $terms;
        $this->wait($reason);
    }

    /**
     * What the ledger says of it stays as it is, and what changed waits
     */
    public function waitToChange(PaymentTerms $terms): void
    {
        $this->wait(WaitReason::Change);
        $this->waitingAmount = $terms->amount;
    }

    /**
     * What the ledger says of it stays as it is, and undoing it waits
     */
    public function waitToBeAnnulled(): void
    {
        $this->wait(WaitReason::Annulment);
    }

    public function beBeforeStart(PaymentTerms $terms): void
    {
        $this->terms = $terms;
        $this->become(PaymentState::BeforeStart);
    }

    public function annul(): void
    {
        $this->become(PaymentState::Annulled);
        $this->beBack();
    }

    /**
     * Its source has it no more. Said once, and not again after somebody has looked at it.
     *
     * @return bool whether it is news
     */
    public function lose(DateTimeImmutable $now): bool
    {
        if ($this->isUnavailable() || $this->keptAt instanceof DateTimeImmutable) {
            return false;
        }

        $this->unavailableSince = $now;

        return true;
    }

    /**
     * Its source has it, again or still
     */
    public function beBack(): void
    {
        $this->unavailableSince = null;
        $this->keptAt = null;
    }

    /**
     * Somebody looked at it: the money was received, whatever its source has now
     */
    public function keep(DateTimeImmutable $now): void
    {
        $this->unavailableSince = null;
        $this->keptAt = $now;
    }

    private function wait(WaitReason $reason): void
    {
        $this->become(PaymentState::Waiting);
        $this->waitsFor = $reason;
    }

    private function become(PaymentState $state): void
    {
        $this->state = $state;
        $this->waitsFor = null;
        $this->waitingAmount = null;
    }
}
