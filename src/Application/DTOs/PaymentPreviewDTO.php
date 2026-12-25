<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What following a source would enter in the ledger now
 */
final readonly class PaymentPreviewDTO
{
    /**
     * @param  array<string, array{count: int, total: Money}>  $accounts  what goes to each account, by its id
     * @param  int  $waiting  those that would wait
     * @param  int  $rejected  those that cannot be read
     * @param  bool  $isWhole  false when there are more than are counted at once
     * @param  PreviewedPaymentsDTO|null  $approved  those of approved years, which go to the first day of an open one, or wait for it
     * @param  PreviewedPaymentsDTO|null  $closed  those that go to the year closed and not approved yet, which they leave outdated
     * @param  bool  $hasYearsNotOpen  whether those not counted may be of one closed or approved
     * @param  bool  $hasYearsApproved  whether they may be of one approved
     * @param  string  $read  what they go by (PaymentPlacement::fingerprint()), which whoever brings them in gives back
     */
    public function __construct(
        public DateTimeImmutable $since,
        public int $count,
        public Money $total,
        public array $accounts,
        public int $waiting,
        public int $rejected,
        public bool $isWhole,
        public ?PreviewedPaymentsDTO $approved,
        public ?PreviewedPaymentsDTO $closed,
        public bool $hasYearsNotOpen,
        public bool $hasYearsApproved,
        public string $read,
    ) {}
}
