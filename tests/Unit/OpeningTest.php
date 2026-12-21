<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\OpeningBalance;
use Modules\Treasury\Domain\ValueObjects\Pending;
use PHPUnit\Framework\TestCase;

final class OpeningTest extends TestCase
{
    public function test_the_social_fund_is_what_there_is_less_what_is_owed(): void
    {
        $opening = new Opening(
            [new OpeningBalance('cash', Money::fromCents(10_000)), new OpeningBalance('bank', Money::fromCents(150_000))],
            [
                $this->equity(EquityKind::Deposit, 'Fianza del local', 30_000),
                $this->equity(EquityKind::Loan, 'Préstamo de la federación', 50_000),
                $this->equity(EquityKind::ThirdParty, 'Pedido conjunto', 4_000),
            ],
            [
                new Pending(null, PendingDirection::Receivable, 'Patrocinio', Money::fromCents(7_000)),
                new Pending(null, PendingDirection::Payable, 'Luz de diciembre', Money::fromCents(2_500)),
            ],
        );

        $this->assertSame(160_000, $opening->treasury()->cents);
        $this->assertSame(197_000, $opening->assets()->cents);
        $this->assertSame(56_500, $opening->debts()->cents);
        $this->assertSame(140_500, $opening->socialFund()->cents);
    }

    public function test_with_nothing_but_the_accounts_it_is_what_they_hold(): void
    {
        $this->assertSame(500, (new Opening([new OpeningBalance('cash', Money::fromCents(500))], [], []))->socialFund()->cents);
    }

    public function test_an_association_that_owes_more_than_it_has_starts_below_zero(): void
    {
        $opening = new Opening(
            [new OpeningBalance('bank', Money::fromCents(-1_000))],
            [$this->equity(EquityKind::Loan, 'Préstamo', 9_000)],
            [],
        );

        $this->assertSame(-10_000, $opening->socialFund()->cents);
    }

    public function test_a_loan_or_a_pending_is_for_more_than_nothing(): void
    {
        foreach ([0, -1, Money::MAX_CENTS + 1] as $cents) {
            foreach ([
                fn (): EquityPosition => $this->equity(EquityKind::Loan, 'Préstamo', $cents),
                static fn (): Pending => new Pending(null, PendingDirection::Payable, 'Luz', Money::fromCents($cents)),
            ] as $make) {
                try {
                    $make();
                    $this->fail($cents.' should be refused');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_a_balance_past_the_cap_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OpeningBalance('bank', Money::fromCents(-Money::MAX_CENTS - 1));
    }

    public function test_the_concept_of_a_pending_is_kept_trimmed_and_never_blank(): void
    {
        $this->assertSame('Luz', (new Pending(null, PendingDirection::Payable, "\u{00A0} Luz ", Money::fromCents(1)))->concept);
        $this->expectException(InvalidArgumentException::class);

        new Pending(null, PendingDirection::Payable, "\u{00A0} ", Money::fromCents(1));
    }

    private function equity(EquityKind $kind, string $name, int $cents): EquityPosition
    {
        return new EquityPosition(null, $kind, CatalogueName::fromString($name), Money::fromCents($cents));
    }
}
