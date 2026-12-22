<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CategoryTest extends TestCase
{
    public function test_income_and_expense_go_to_a_line_of_the_model(): void
    {
        $rent = $this->category(CategoryType::Expense, ModelLine::OtherCosts);
        $loan = $this->category(CategoryType::Equity, null, EquityKind::Loan);

        $this->assertSame(ModelLine::OtherCosts, $rent->line);
        $this->assertNull($loan->line);
        $this->assertSame(EquityKind::Loan, $loan->equityKind);
    }

    /**
     * @return array<string, array{CategoryType, ModelLine|null, EquityKind|null, bool, ReservedCategory|null, bool}>
     */
    public static function impossible(): array
    {
        return [
            'an expense with no line' => [CategoryType::Expense, null, null, false, null, true],
            'an expense on a line of income' => [CategoryType::Expense, ModelLine::MembershipFees, null, false, null, true],
            'income on a line of expense' => [CategoryType::Income, ModelLine::Supplies, null, false, null, true],
            'an expense with a kind of equity' => [CategoryType::Expense, ModelLine::Supplies, EquityKind::Loan, false, null, true],
            'equity with no kind' => [CategoryType::Equity, null, null, false, null, true],
            'equity on a line' => [CategoryType::Equity, ModelLine::Supplies, EquityKind::Loan, false, null, true],
            'prizes that are income' => [CategoryType::Income, ModelLine::OtherIncome, null, true, null, true],
            'prizes that are equity' => [CategoryType::Equity, null, EquityKind::Loan, true, null, true],
            'a reserved one on another line' => [CategoryType::Income, ModelLine::OtherIncome, null, false, ReservedCategory::MembershipFees, true],
            'a reserved one switched off' => [CategoryType::Income, ModelLine::MembershipFees, null, false, ReservedCategory::MembershipFees, false],
        ];
    }

    #[DataProvider('impossible')]
    public function test_what_makes_no_sense_is_no_category(CategoryType $type, ?ModelLine $line, ?EquityKind $kind, bool $isPrize, ?ReservedCategory $reserved, bool $isActive): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->category($type, $line, $kind, $isPrize, $reserved, $isActive);
    }

    public function test_the_fingerprint_changes_with_anything_the_form_holds(): void
    {
        $category = $this->category(CategoryType::Expense, ModelLine::MonetaryAid);

        $this->assertSame($category->fingerprint(), $this->category(CategoryType::Expense, ModelLine::MonetaryAid)->fingerprint());

        foreach ([
            $this->category(CategoryType::Expense, ModelLine::NonMonetaryAid),
            $this->category(CategoryType::Expense, ModelLine::MonetaryAid, isPrize: true),
            $this->category(CategoryType::Expense, ModelLine::MonetaryAid, isActive: false),
            $this->category(CategoryType::Expense, ModelLine::MonetaryAid, name: 'Otra'),
        ] as $other) {
            $this->assertNotSame($category->fingerprint(), $other->fingerprint());
        }

        // The type alone, on the one line both take, and the kind of equity alone
        $this->assertNotSame(
            $this->category(CategoryType::Expense, ModelLine::Exceptional)->fingerprint(),
            $this->category(CategoryType::Income, ModelLine::Exceptional)->fingerprint(),
        );
        $this->assertNotSame(
            $this->category(CategoryType::Equity, null, EquityKind::Loan)->fingerprint(),
            $this->category(CategoryType::Equity, null, EquityKind::Deposit)->fingerprint(),
        );
    }

    public function test_the_reserved_ones_are_income_on_the_lines_of_the_model(): void
    {
        $this->assertSame(ModelLine::MembershipFees, ReservedCategory::MembershipFees->line());
        $this->assertSame(ModelLine::GrantsAndDonations, ReservedCategory::Grants->line());

        foreach (ReservedCategory::cases() as $reserved) {
            $this->assertTrue($reserved->line()->takes(CategoryType::Income));
        }
    }

    /**
     * The income statement of the Resolution of 26 March 2013 (BOE-A-2013-3736), but for what a
     * cash book never has: stocks, depreciation, provisions, financial instruments and currencies
     */
    public function test_the_lines_are_those_of_the_official_model(): void
    {
        $numbers = static fn (CategoryType $type): array => array_map(static fn (ModelLine $line): string => $line->number(), ModelLine::of($type));

        $this->assertSame(['1.a', '1.b', '1.c', '1.d', '1.e', '2', '7', '13', '', '14'], $numbers(CategoryType::Income));
        $this->assertSame(['3.a', '3.b', '3.c', '3.d', '6', '8', '9', '', '15', '19'], $numbers(CategoryType::Expense));
        $this->assertSame([], ModelLine::of(CategoryType::Equity));
    }

    private function category(CategoryType $type, ?ModelLine $line, ?EquityKind $kind = null, bool $isPrize = false, ?ReservedCategory $reserved = null, bool $isActive = true, string $name = 'Partida'): Category
    {
        return new Category('019b0000-0000-7000-8000-000000000001', CatalogueName::fromString($name), $type, $line, $kind, $isPrize, $isActive, $reserved);
    }
}
