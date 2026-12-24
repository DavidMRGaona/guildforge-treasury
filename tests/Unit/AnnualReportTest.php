<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnnualReportTest extends TestCase
{
    public function test_a_blank_text_is_none(): void
    {
        $report = new AnnualReport(" \n\u{00A0}", Money::fromCents(0), ' ');

        $this->assertSame([null, 0, null], [$report->text, $report->inventoryValue?->cents, $report->inventoryReference]);
        $this->assertSame((new AnnualReport('Uno'))->fingerprint(), (new AnnualReport(' Uno '))->fingerprint());
        $this->assertNotSame((new AnnualReport)->fingerprint(), $report->fingerprint());
    }

    /**
     * @param  array{string|null, int|null, string|null}  $with
     */
    #[DataProvider('refused')]
    public function test_what_it_cannot_say_is_refused(array $with): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AnnualReport($with[0], $with[1] === null ? null : Money::fromCents($with[1]), $with[2]);
    }

    /**
     * @return array<string, array{array{string|null, int|null, string|null}}>
     */
    public static function refused(): array
    {
        return [
            'a text too long' => [[str_repeat('a', AnnualReport::TEXT_MAX_LENGTH + 1), null, null]],
            'a reference too long' => [[null, 100, str_repeat('a', AnnualReport::REFERENCE_MAX_LENGTH + 1)]],
            'a value below zero' => [[null, -1, null]],
            'a reference of no value' => [[null, null, 'Inventario']],
        ];
    }
}
