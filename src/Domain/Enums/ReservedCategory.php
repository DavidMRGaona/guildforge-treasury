<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * The categories the treasury itself files money in. They may be renamed, and nothing else: never
 * deleted, switched off nor moved to another line.
 */
enum ReservedCategory: string
{
    /** «Cuotas de asociados»: where the fees that come from the members go */
    case MembershipFees = 'membership_fees';

    /** «Subvenciones de la actividad»: where what is received of a grant goes */
    case Grants = 'grants';

    public function line(): ModelLine
    {
        return match ($this) {
            self::MembershipFees => ModelLine::MembershipFees,
            self::Grants => ModelLine::GrantsAndDonations,
        };
    }
}
