<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Money that comes in or goes out without being income or expense
 */
enum EquityKind: string
{
    /** Lent to the association, to be paid back */
    case Loan = 'loan';

    /** Left by the association as a guarantee, to be recovered */
    case Deposit = 'deposit';

    /** Held for others, to be handed over (an order placed together) */
    case ThirdParty = 'third_party';

    /**
     * Whether what is left of it is a debt of the association; otherwise it is its own
     */
    public function isOwed(): bool
    {
        return $this !== self::Deposit;
    }
}
