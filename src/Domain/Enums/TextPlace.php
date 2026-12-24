<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Every place where the treasury keeps a text that may name somebody. A new one is added here, and
 * then it is searched like the others; a test fails while any column of the module is in neither list.
 */
enum TextPlace: string
{
    case AccountName = 'accounts.name';
    case AccountIban = 'accounts.iban';
    case CategoryName = 'categories.name';
    case ActivityName = 'activities.name';
    case ActivityDescription = 'activities.description';
    case EntryConcept = 'entries.concept';
    case EntryCounterparty = 'entries.counterparty';
    case EntryNotes = 'entries.notes';
    case VoucherUrl = 'vouchers.url';
    case VoucherDocumentNumber = 'vouchers.document_number';
    case VoucherIssuerTaxId = 'vouchers.issuer_tax_id';
    case PaymentConcept = 'payments.concept';
    case PendingConcept = 'pendings.concept';
    case WriteOffReason = 'write_offs.reason';
    case BudgetMinutes = 'budgets.minutes';
    case BudgetLineName = 'budget_lines.category_name';
    case BalanceCheckNote = 'balance_checks.note';
    case GrantGranter = 'grants.granter';
    case GrantReference = 'grants.reference';
    case GrantPurpose = 'grants.purpose';
    case GrantReport = 'grants.report';
    case GrantNotes = 'grants.notes';
    case AnnualReport = 'annual_accounts.report';
    case AnnualInventoryReference = 'annual_accounts.inventory_reference';
    case AnnualMinutes = 'annual_accounts.minutes';

    /** The names in the copy a fiscal year was closed with */
    case AnnualFigures = 'annual_accounts.figures';
    case StatementText = 'statement_lines.text';
    case StatementNote = 'statement_lines.discard_note';

    /** What the history says anything was, and became */
    case History = 'changes.changes';

    /**
     * Where a person would look for it: the part of the treasury it is in
     */
    public function area(): string
    {
        return match ($this) {
            self::AccountName, self::AccountIban, self::CategoryName => 'catalogue',
            self::ActivityName, self::ActivityDescription => 'activities',
            self::EntryConcept, self::EntryCounterparty, self::EntryNotes, self::PaymentConcept => 'ledger',
            self::VoucherUrl, self::VoucherDocumentNumber, self::VoucherIssuerTaxId => 'vouchers',
            self::PendingConcept, self::WriteOffReason => 'pendings',
            self::BudgetMinutes, self::BudgetLineName => 'budgets',
            self::BalanceCheckNote => 'checks',
            self::GrantGranter, self::GrantReference, self::GrantPurpose, self::GrantReport, self::GrantNotes => 'grants',
            self::AnnualReport, self::AnnualInventoryReference, self::AnnualMinutes, self::AnnualFigures => 'closings',
            self::StatementText, self::StatementNote => 'statements',
            self::History => 'history',
        };
    }
}
