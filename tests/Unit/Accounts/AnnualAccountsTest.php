<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Accounts;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\Accounts\ActivityOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceSheet;
use Modules\Treasury\Domain\ValueObjects\Accounts\BudgetOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\CategoryResult;
use Modules\Treasury\Domain\ValueObjects\Accounts\CheckedBalance;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\IncomeStatement;
use Modules\Treasury\Domain\ValueObjects\Accounts\PlannedCategory;
use Modules\Treasury\Domain\ValueObjects\Accounts\PublicFunding;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class AnnualAccountsTest extends TestCase
{
    public function test_what_is_stored_is_read_back_as_it_was(): void
    {
        $accounts = $this->accounts();

        $this->assertEquals($accounts, AnnualAccounts::fromJson($accounts->toJson()));
        $this->assertSame($accounts->fingerprint(), AnnualAccounts::fromJson($accounts->toJson())->fingerprint());
        $this->assertNotSame($accounts->fingerprint(), $this->accounts('Suministros y luz')->fingerprint());
    }

    public function test_the_first_year_says_what_it_started_with(): void
    {
        $opening = $this->accounts()->openingBalance();

        $this->assertSame([5_000, 1_000, 4_000, 0], [$opening->assets()->cents, $opening->debts()->cents, $opening->netWorth()->cents, $opening->gap()->cents]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function broken(): array
    {
        return [
            'another format' => [['format' => 2]],
            'an amount that is no number' => [['public_funding' => ['received_cents' => '100', 'income_cents' => 1]]],
            'something missing' => [['balance' => ['items' => []]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('broken')]
    public function test_what_cannot_be_read_is_never_guessed(array $change): void
    {
        $stored = json_decode($this->accounts()->toJson(), true);
        $this->assertIsArray($stored);

        $this->expectException(UnexpectedValueException::class);

        AnnualAccounts::fromJson((string) json_encode([...$stored, ...$change]));
    }

    public function test_the_result_and_the_balance_add_up(): void
    {
        $accounts = $this->accounts();

        $this->assertSame([10_000, 9_000, 1_000], [$accounts->result->total(CategoryType::Income)->cents, $accounts->result->total(CategoryType::Expense)->cents, $accounts->result->surplus()->cents]);
        $this->assertSame(['membership_fees' => 10_000, 'other_costs' => -9_000], array_map(static fn (Money $amount): int => $amount->cents, $accounts->result->byLine()));
        $this->assertSame([16_000, 9_000, 7_000, 0], [$accounts->balance->assets()->cents, $accounts->balance->debts()->cents, $accounts->balance->netWorth()->cents, $accounts->balance->gap()->cents]);
        $this->assertSame([8_000, 9_000], [$accounts->budget->planned(CategoryType::Expense)?->cents, $accounts->budget->actual(CategoryType::Expense)->cents]);
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: bool, 3?: int, 4?: int}> of what came in, grants and all; and of what counts, in euros
     */
    public static function funding(): array
    {
        return [
            'a hundred thousand' => [100_000, 1_000_000, false],
            'more than that' => [100_001, 1_000_000, true],
            'forty percent' => [5_000, 12_500, true],
            'less than forty percent' => [5_000, 12_501, false],
            'all of it, and little' => [4_999, 4_999, false],
            'nothing at all' => [0, 0, false],
            'of what counts, though next to none came in' => [0, 1_000, true, 6_000, 7_000],
            'over the hundred thousand of what counts' => [0, 1_000, true, 100_001, 1_000_000],
            'a part of each, never one over the other' => [5_000, 20_000, false, 1_000, 6_000],
        ];
    }

    #[DataProvider('funding')]
    public function test_when_to_look_at_the_law_on_transparency(int $received, int $collected, bool $mayApply, int $imputed = 0, int $income = 0): void
    {
        $this->assertSame($mayApply, (new PublicFunding(...array_map(static fn (int $euros): Money => Money::fromCents($euros * 100), [$received, $collected, $imputed, $income])))->mayApply());
    }

    private function accounts(string $bills = 'Suministros'): AnnualAccounts
    {
        $money = Money::fromCents(...);
        $costs = new PlannedCategory('bills', $bills, CategoryType::Expense, ModelLine::OtherCosts, $money(8_000), $money(9_000), $money(9_000));

        return new AnnualAccounts(
            '2026',
            new DateTimeImmutable('2026-01-01'),
            new DateTimeImmutable('2026-12-31'),
            new IncomeStatement([
                new CategoryResult('fees', 'Cuotas', CategoryType::Income, ModelLine::MembershipFees, $money(10_000), $money(0)),
                new CategoryResult('bills', $bills, CategoryType::Expense, ModelLine::OtherCosts, $money(0), $money(9_000)),
            ]),
            new BalanceSheet([
                new BalanceItem(BalanceSection::Treasury, 'Banco', $money(16_000), id: 'bank'),
                new BalanceItem(BalanceSection::Payables, 'Luz', $money(9_000), '2026', 'pending'),
            ], $money(4_000), $money(2_000), $money(1_000)),
            new BudgetOutcome(2, new DateTimeImmutable('2026-03-14'), 'Acta 1/2026', [$costs]),
            [new ActivityOutcome('conference', 'Jornadas', new BudgetOutcome(null, null, null, [$costs]))],
            [new GrantOutcome('grant', 'Ayuntamiento', '2026/14', 'Jornadas', GrantStatus::Granted, $money(100), new DateTimeImmutable('2026-02-01'), ...array_fill(0, 10, $money(1)))],
            [new CheckedBalance('bank', 'Banco', $money(16_000), null)],
            new PublicFunding($money(1), $money(9_000), $money(2), $money(10_000)),
            [new BalanceItem(BalanceSection::Treasury, 'Banco', $money(5_000), id: 'bank'), new BalanceItem(BalanceSection::Loans, 'Préstamo', $money(1_000), id: 'loan')],
        );
    }
}
