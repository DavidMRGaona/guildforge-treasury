<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use Modules\Treasury\Domain\Enums\PaymentMethod;
use Modules\Treasury\Domain\Enums\SettingsRefusal;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use PHPUnit\Framework\TestCase;

final class TreasurySettingsTest extends TestCase
{
    public function test_it_reads_what_is_stored_and_writes_it_back(): void
    {
        $stored = [
            'fiscal_year_start_month' => 9,
            'payment_accounts' => ['cash' => 'caja', 'transfer' => 'banco', 'card' => null],
            'unclassified_account' => 'dudas',
        ];
        $settings = TreasurySettings::fromStored($stored);

        $this->assertSame(9, $settings->startMonth->value);
        $this->assertSame('caja', $settings->accountFor(PaymentMethod::Cash));
        $this->assertSame('banco', $settings->accountFor(PaymentMethod::Transfer));
        $this->assertNull($settings->accountFor(PaymentMethod::Card));
        $this->assertSame('dudas', $settings->unclassifiedAccountId);
        $this->assertSame($stored, $settings->toStored());
    }

    public function test_what_cannot_be_read_takes_its_default(): void
    {
        foreach ([[], ['fiscal_year_start_month' => 13, 'payment_accounts' => 'x', 'unclassified_account' => 3], ['fiscal_year_start_month' => 'enero']] as $stored) {
            $settings = TreasurySettings::fromStored($stored);

            $this->assertSame(1, $settings->startMonth->value);
            $this->assertNull($settings->accountFor(PaymentMethod::Cash));
            $this->assertNull($settings->unclassifiedAccountId);
        }

        // As a select hands it over
        $this->assertSame(9, TreasurySettings::fromStored(['fiscal_year_start_month' => '9'])->startMonth->value);
    }

    public function test_the_unclassified_account_is_never_the_one_of_a_payment_method(): void
    {
        $this->assertSame(SettingsRefusal::UnclassifiedAccountShared, $this->settings('caja')->refusal());
        $this->assertNull($this->settings('dudas')->refusal());
        $this->assertNull($this->settings(null)->refusal());
    }

    public function test_it_names_every_account_it_uses_once(): void
    {
        $settings = new TreasurySettings(StartMonth::of(1), ['cash' => 'caja', 'transfer' => 'banco', 'card' => 'banco'], 'dudas');

        $this->assertSame(['caja', 'banco', 'dudas'], $settings->accountIds());
        $this->assertTrue($settings->uses('dudas'));
        $this->assertFalse($settings->uses('otra'));
    }

    private function settings(?string $unclassified): TreasurySettings
    {
        return new TreasurySettings(StartMonth::of(1), ['cash' => 'caja', 'transfer' => 'banco'], $unclassified);
    }
}
