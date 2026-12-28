<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Accounts;

use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The copy of a closed year does not say what had been let go of a grant: it is worked out from what it
 * does say, so the year after tells only what is new
 */
final class GrantOutcomeTest extends TestCase
{
    /**
     * In euros, of 1.000 € granted
     *
     * @return iterable<string, array{array<string, int|bool>, int}>
     */
    public static function copies(): iterable
    {
        yield 'closed, and nothing owed' => [['received' => 1_000, 'spent' => 600, 'position' => 0], 400];
        yield 'closed by the version that still owed it' => [['received' => 1_000, 'spent' => 600, 'position' => -400], 0];
        yield 'closed, with a part spent later' => [['received' => 1_000, 'spent' => 600, 'position' => -300], 100];
        yield 'not closed' => [['received' => 1_000, 'spent' => 600, 'position' => -400, 'open' => true], 0];
        yield 'left over of the opening' => [['already' => 1_000, 'spentBefore' => 600, 'position' => 0], 0];
        yield 'given up of the opening' => [['already' => 1_000, 'received' => 600, 'spent' => 500, 'lost' => 1_000, 'position' => 0], 100];
        // 1.000 € with 600 € spent, given back 400 € and the first 100 € of them undone: they are pending again
        yield 'pending again as the opening had it' => [['already' => 1_000, 'spentBefore' => 600, 'repaid' => 400, 'granted' => 500, 'toPay' => 100, 'position' => 0], 0];
        yield 'over what was granted' => [['received' => 1_200, 'spent' => 1_200, 'position' => 0], 200];
    }

    /**
     * @param  array<string, int|bool>  $data
     */
    #[DataProvider('copies')]
    public function test_what_a_copy_had_let_go(array $data, int $letGo): void
    {
        $euros = static fn (string $key): Money => Money::fromCents((int) ($data[$key] ?? 0) * 100);
        $copy = new GrantOutcome(
            'a', 'Ayuntamiento', '2026/14', 'Jornadas', ($data['open'] ?? false) ? GrantStatus::Granted : GrantStatus::Closed, isset($data['granted']) ? $euros('granted') : Money::fromCents(100_000), null,
            received: $euros('received'), spent: $euros('spent'), repaid: $euros('repaid'),
            receivedUntil: $euros('received'), spentUntil: $euros('spent'), repaidUntil: $euros('repaid'),
            income: Money::zero(), earnedBefore: $euros('already'), earned: $euros('position')->plus($euros('already'))->plus($euros('received'))->minus($euros('repaid')), position: $euros('position'),
            already: $euros('already'), spentBefore: $euros('spentBefore'),
        );

        $this->assertSame($letGo * 100, $copy->letGo($euros('lost'), $euros('toPay'))->cents);
    }
}
