<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a movement of equity does with what is left of its loan, deposit or money held for others
 */
enum EquityMovement: string
{
    case LoanReceived = 'loan_received';

    case LoanRepaid = 'loan_repaid';

    case DepositGiven = 'deposit_given';

    case DepositRecovered = 'deposit_recovered';

    case ThirdPartyCollected = 'third_party_collected';

    case ThirdPartyHandedOver = 'third_party_handed_over';

    public function kind(): EquityKind
    {
        return match ($this) {
            self::LoanReceived, self::LoanRepaid => EquityKind::Loan,
            self::DepositGiven, self::DepositRecovered => EquityKind::Deposit,
            self::ThirdPartyCollected, self::ThirdPartyHandedOver => EquityKind::ThirdParty,
        };
    }

    /**
     * Whether money comes into the account; otherwise it goes out
     */
    public function isMoneyIn(): bool
    {
        return in_array($this, [self::LoanReceived, self::DepositRecovered, self::ThirdPartyCollected], true);
    }
}
