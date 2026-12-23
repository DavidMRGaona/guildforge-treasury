<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;

/**
 * Twelve months of the association's accounts, from the first day of a month. Years follow one
 * another with no gap. One is open until it is closed, waits for the general assembly (and may be
 * reopened meanwhile) and is final once approved.
 */
final class FiscalYear
{
    /** "2027", or "2026-2027" when it crosses two years */
    public readonly string $label;

    public readonly DateTimeImmutable $endsOn;

    private function __construct(
        public readonly string $id,
        public readonly int $position,
        public readonly DateTimeImmutable $startsOn,
        public private(set) FiscalYearStatus $status,
        public readonly ?string $openedBy,
        /** Payments of other modules changed its figures once closed: what was closed is not true any more */
        public private(set) bool $isOutdated = false,
    ) {
        if ($startsOn->format('j') !== '1') {
            throw new InvalidArgumentException('A fiscal year starts on the first day of a month');
        }

        $this->endsOn = $startsOn->modify('+12 months')->modify('-1 day');
        $from = $startsOn->format('Y');
        $to = $this->endsOn->format('Y');
        $this->label = $from === $to ? $from : $from.'-'.$to;
    }

    /**
     * @throws InvalidArgumentException when it does not start on the first day of a month
     */
    public static function first(string $id, DateTimeImmutable $startsOn, ?string $openedBy): self
    {
        return new self($id, 1, $startsOn->setTime(0, 0), FiscalYearStatus::Open, $openedBy);
    }

    /**
     * The one that follows this one
     */
    public function next(string $id, ?string $openedBy): self
    {
        return new self($id, $this->position + 1, $this->endsOn->modify('+1 day'), FiscalYearStatus::Open, $openedBy);
    }

    /**
     * A year as it was stored
     */
    public static function restore(string $id, int $position, DateTimeImmutable $startsOn, FiscalYearStatus $status, ?string $openedBy, bool $isOutdated = false): self
    {
        return new self($id, $position, $startsOn->setTime(0, 0), $status, $openedBy, $isOutdated);
    }

    /**
     * The only one with opening balances of its own: any other starts with what the previous left
     */
    public function isFirst(): bool
    {
        return $this->position === 1;
    }

    public function isOpen(): bool
    {
        return $this->status === FiscalYearStatus::Open;
    }

    /**
     * @throws FiscalYearRefusedException unless it is open
     */
    public function close(): void
    {
        $this->assertNotApproved();

        if (! $this->isOpen()) {
            throw FiscalYearRefusedException::because(FiscalYearRefusal::NotOpen);
        }

        $this->status = FiscalYearStatus::Closed;
    }

    /**
     * @throws FiscalYearRefusedException unless it is closed waiting for approval
     */
    public function reopen(): void
    {
        $this->assertClosed();
        $this->status = FiscalYearStatus::Open;
        $this->isOutdated = false;
    }

    /**
     * @throws FiscalYearRefusedException unless it is closed waiting for approval, with the figures it was closed with
     */
    public function approve(): void
    {
        $this->assertClosed();

        if ($this->isOutdated) {
            throw FiscalYearRefusedException::because(FiscalYearRefusal::Outdated);
        }

        $this->status = FiscalYearStatus::Approved;
    }

    private function assertClosed(): void
    {
        $this->assertNotApproved();

        if ($this->status !== FiscalYearStatus::Closed) {
            throw FiscalYearRefusedException::because(FiscalYearRefusal::NotClosed);
        }
    }

    private function assertNotApproved(): void
    {
        if ($this->status === FiscalYearStatus::Approved) {
            throw FiscalYearRefusedException::because(FiscalYearRefusal::Approved);
        }
    }
}
