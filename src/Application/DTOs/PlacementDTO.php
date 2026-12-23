<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\WaitReason;

/**
 * Where a payment goes in the ledger: a day of a year and an account, or why nowhere for now
 */
final readonly class PlacementDTO
{
    /**
     * @param  bool  $isMoved  it goes to another day than its own, whose year is approved
     * @param  bool  $isBeforeStart  the opening balances have it already
     */
    private function __construct(
        public ?FiscalYear $year = null,
        public ?DateTimeImmutable $day = null,
        public ?string $accountId = null,
        public ?WaitReason $waitsFor = null,
        public bool $isMoved = false,
        public bool $isBeforeStart = false,
    ) {}

    public static function on(DateTimeImmutable $day, FiscalYear $year, string $accountId, bool $isMoved): self
    {
        return new self($year, $day, $accountId, isMoved: $isMoved);
    }

    public static function waiting(WaitReason $reason): self
    {
        return new self(waitsFor: $reason);
    }

    public static function beforeStart(): self
    {
        return new self(isBeforeStart: true);
    }
}
