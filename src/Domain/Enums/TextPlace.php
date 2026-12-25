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

    public function treatment(): NameTreatment
    {
        return match ($this) {
            self::VoucherUrl => NameTreatment::ByHand,
            self::VoucherIssuerTaxId, self::AccountIban => NameTreatment::Emptied,
            default => NameTreatment::Replaced,
        };
    }

    /**
     * How long it may be, for one that grows when the name goes; null when nothing stops it
     */
    public function maxLength(): ?int
    {
        return match ($this) {
            self::AccountName, self::CategoryName, self::ActivityName, self::BudgetLineName => 80,
            self::VoucherDocumentNumber => 60,
            self::GrantReference => 120,
            self::EntryCounterparty, self::GrantGranter => 150,
            self::EntryConcept, self::PaymentConcept, self::PendingConcept, self::BudgetMinutes, self::AnnualInventoryReference, self::AnnualMinutes, self::StatementNote => 200,
            self::BalanceCheckNote, self::StatementText => 500,
            self::ActivityDescription, self::EntryNotes, self::WriteOffReason, self::GrantPurpose, self::GrantNotes => 1_000,
            self::GrantReport, self::AnnualReport => 20_000,
            self::VoucherUrl, self::VoucherIssuerTaxId, self::AccountIban, self::AnnualFigures, self::History => null,
        };
    }

    /**
     * Whether no two may be called the same, whatever their capitals
     */
    public function isUnique(): bool
    {
        return in_array($this, [self::AccountName, self::CategoryName, self::ActivityName], true);
    }
}
