<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use App\Application\Payments\Enums\PaymentReadOutcome;
use DateTimeImmutable;

/**
 * A source of payments: one some module offers now, one the ledger follows, or both
 */
final readonly class PaymentSourceDTO
{
    /**
     * @param  bool  $isOffered  its module is on and offers it now
     * @param  bool  $isPassing  a pass over it is under way
     * @param  DateTimeImmutable|null  $passedAt  when the last pass that got to its end did
     * @param  PaymentReadOutcome|null  $outcome  how the last one went: failed too when it was cut short
     * @param  list<string>  $rejectedIds  payments it holds that could not be read, as far as they have an id
     * @param  int  $rejectedCount  all of them
     */
    public function __construct(
        public string $type,
        public string $label,
        public bool $isOffered,
        public bool $isActive,
        public bool $isPassing = false,
        public ?DateTimeImmutable $passedAt = null,
        public ?PaymentReadOutcome $outcome = null,
        public array $rejectedIds = [],
        public int $rejectedCount = 0,
    ) {}
}
