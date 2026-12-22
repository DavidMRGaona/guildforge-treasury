<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * The lines of the income statement a category goes to. A closed list, taken from the model of the
 * accounting plan for small non-profit entities (Resolution of the ICAC of 26 March 2013,
 * BOE-A-2013-3736, third part), which very small ones use too. In the order of the model.
 *
 * Left out, since a cash book with no assets of its own never has any of it: 4 and 5 (stocks and
 * work for its own assets), 10 to 12 (depreciation, capital grants, provisions) and 16 to 18
 * (financial instruments and currencies).
 */
enum ModelLine: string
{
    case MembershipFees = 'membership_fees';

    case UserContributions = 'user_contributions';

    case Sponsorship = 'sponsorship';

    case GrantsAndDonations = 'grants_and_donations';

    case RecoveredAid = 'recovered_aid';

    case Trading = 'trading';

    case MonetaryAid = 'monetary_aid';

    case NonMonetaryAid = 'non_monetary_aid';

    case CollaborationAndBoard = 'collaboration_and_board';

    case RepaidGrants = 'repaid_grants';

    case Supplies = 'supplies';

    case OtherIncome = 'other_income';

    case Staff = 'staff';

    case OtherCosts = 'other_costs';

    case AssetDisposals = 'asset_disposals';

    /**
     * What is exceptional and significant (floods, fines…). The model has no number for it: its
     * rules (6.ª, 1.f) ask for a line with this name when there is any
     */
    case Exceptional = 'exceptional';

    case FinancialIncome = 'financial_income';

    case FinancialCosts = 'financial_costs';

    case ProfitTax = 'profit_tax';

    /**
     * Those a type of category may go to, in the order of the model
     *
     * @return list<self>
     */
    public static function of(CategoryType $type): array
    {
        return array_values(array_filter(self::cases(), static fn (self $line): bool => $line->takes($type)));
    }

    /**
     * Its number in the model; blank for the one that has none
     */
    public function number(): string
    {
        return match ($this) {
            self::MembershipFees => '1.a',
            self::UserContributions => '1.b',
            self::Sponsorship => '1.c',
            self::GrantsAndDonations => '1.d',
            self::RecoveredAid => '1.e',
            self::Trading => '2',
            self::MonetaryAid => '3.a',
            self::NonMonetaryAid => '3.b',
            self::CollaborationAndBoard => '3.c',
            self::RepaidGrants => '3.d',
            self::Supplies => '6',
            self::OtherIncome => '7',
            self::Staff => '8',
            self::OtherCosts => '9',
            self::AssetDisposals => '13',
            self::Exceptional => '',
            self::FinancialIncome => '14',
            self::FinancialCosts => '15',
            self::ProfitTax => '19',
        };
    }

    public function takes(CategoryType $type): bool
    {
        return match ($this) {
            self::Exceptional => $type !== CategoryType::Equity,
            self::MembershipFees, self::UserContributions, self::Sponsorship, self::GrantsAndDonations, self::RecoveredAid,
            self::Trading, self::OtherIncome, self::AssetDisposals, self::FinancialIncome => $type === CategoryType::Income,
            self::MonetaryAid, self::NonMonetaryAid, self::CollaborationAndBoard, self::RepaidGrants, self::Supplies,
            self::Staff, self::OtherCosts, self::FinancialCosts, self::ProfitTax => $type === CategoryType::Expense,
        };
    }
}
