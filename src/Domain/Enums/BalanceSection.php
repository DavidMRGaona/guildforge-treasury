<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Where something the association has or owes goes in the balance sheet, in the order it is told
 */
enum BalanceSection: string
{
    case Treasury = 'treasury';

    case Deposits = 'deposits';

    case Receivables = 'receivables';

    case GrantsReceivable = 'grants_receivable';

    /** Paid for others before they gave it: they owe it */
    case ThirdPartyAdvances = 'third_party_advances';

    /** A bank account below zero is money the bank lends */
    case Overdrafts = 'overdrafts';

    case Loans = 'loans';

    case ThirdParties = 'third_parties';

    case Payables = 'payables';

    case GrantsUnspent = 'grants_unspent';

    /**
     * What the association has; the rest is what it owes
     */
    public function isAsset(): bool
    {
        return in_array($this, [self::Treasury, self::Deposits, self::Receivables, self::GrantsReceivable, self::ThirdPartyAdvances], true);
    }

    /**
     * @return list<self>
     */
    public static function of(bool $assets): array
    {
        return array_values(array_filter(self::cases(), static fn (self $section): bool => $section->isAsset() === $assets));
    }
}
