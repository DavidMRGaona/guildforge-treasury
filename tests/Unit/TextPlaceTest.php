<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Domain\ValueObjects\StatementText;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use PHPUnit\Framework\TestCase;

final class TextPlaceTest extends TestCase
{
    /** What takes the place of a name is as long as whatever writes there lets it be */
    public function test_each_text_is_as_long_as_it_may_be_written(): void
    {
        $lengths = [];

        foreach (TextPlace::cases() as $place) {
            $lengths[$place->value] = $place->maxLength();
        }

        $this->assertSame([
            'accounts.name' => CatalogueName::MAX_LENGTH,
            'accounts.iban' => null,
            'categories.name' => CatalogueName::MAX_LENGTH,
            'activities.name' => CatalogueName::MAX_LENGTH,
            'activities.description' => Activity::DESCRIPTION_MAX_LENGTH,
            'entries.concept' => Entry::CONCEPT_MAX_LENGTH,
            'entries.counterparty' => Entry::COUNTERPARTY_MAX_LENGTH,
            'entries.notes' => Entry::NOTES_MAX_LENGTH,
            'vouchers.url' => null,
            'vouchers.document_number' => Voucher::DOCUMENT_NUMBER_MAX_LENGTH,
            'vouchers.issuer_tax_id' => null,
            'payments.concept' => Entry::CONCEPT_MAX_LENGTH,
            'pendings.concept' => Pending::CONCEPT_MAX_LENGTH,
            'write_offs.reason' => WriteOff::REASON_MAX_LENGTH,
            'budgets.minutes' => Budget::MINUTES_MAX_LENGTH,
            'budget_lines.category_name' => CatalogueName::MAX_LENGTH,
            'balance_checks.note' => BalanceCheck::NOTE_MAX_LENGTH,
            'grants.granter' => Grant::GRANTER_MAX_LENGTH,
            'grants.reference' => Grant::REFERENCE_MAX_LENGTH,
            'grants.purpose' => Grant::PURPOSE_MAX_LENGTH,
            'grants.report' => Grant::REPORT_MAX_LENGTH,
            'grants.notes' => Grant::NOTES_MAX_LENGTH,
            'annual_accounts.report' => AnnualReport::TEXT_MAX_LENGTH,
            'annual_accounts.inventory_reference' => AnnualReport::REFERENCE_MAX_LENGTH,
            'annual_accounts.minutes' => 200,
            'annual_accounts.figures' => null,
            'statement_lines.text' => StatementText::MAX_LENGTH,
            'statement_lines.discard_note' => StatementLine::NOTE_MAX_LENGTH,
            'changes.changes' => null,
        ], $lengths);
    }
}
