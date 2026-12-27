<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Accounts;

use Modules\Treasury\Domain\ValueObjects\Accounts\GrantRecognition;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a grant is income of, and what is left of it as a debt or to be collected, in euros
 */
final class GrantRecognitionTest extends TestCase
{
    /**
     * @return array<string, array{array<string, int|bool>, int, int, int}> income of the year, repayment that is a cost, position
     */
    public static function cases(): array
    {
        return [
            'collected and spent in part: the rest is owed' => [['granted' => 2_000, 'received' => 2_000, 'spent' => 1_500], 1_500, 0, -500],
            'spent and not collected yet' => [['granted' => 800, 'spent' => 600], 600, 0, 600],
            'spent past what was granted: nobody pays the rest' => [['granted' => 800, 'received' => 300, 'spent' => 1_000], 800, 0, 500],
            'spent before it was granted: neither income nor to be collected' => [['granted' => 800, 'grantedByThen' => false, 'spent' => 600], 0, 0, 0],
            'collected before the day it says it was granted' => [['granted' => 800, 'grantedByThen' => false, 'received' => 300, 'spent' => 600], 300, 0, 0],
            'the following year only what is spent then' => [['granted' => 2_000, 'received' => 2_000, 'spent' => 2_000, 'before' => 1_500], 500, 0, 0],
            'what was left is given back: no cost, it was owed' => [['granted' => 2_000, 'received' => 2_000, 'spent' => 1_500, 'repaid' => 500, 'repaidNow' => 500, 'before' => 1_500], 0, 0, 0],
            'given back what counted another year: a cost' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 1_000, 'repaid' => 200, 'repaidNow' => 200, 'before' => 1_000], 0, 200, 0],
            'left over and turned down, both given back' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 700, 'repaid' => 500, 'repaidNow' => 500, 'before' => 700], 0, 200, 0],
            'given back the year it was spent: it only counts for less' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 1_000, 'repaid' => 200, 'repaidNow' => 200], 800, 0, 0],
            'less was granted after all' => [['granted' => 900, 'received' => 500, 'spent' => 1_000, 'before' => 1_000], -100, 0, 400],
            'more came in than was granted, and that was given back' => [['granted' => 1_000, 'received' => 1_200, 'spent' => 1_000, 'repaid' => 200, 'repaidNow' => 200, 'receivedNow' => 1_200], 1_000, 0, 0],
            'the same before the day it says it was granted' => [['granted' => 1_000, 'grantedByThen' => false, 'received' => 1_200, 'spent' => 1_000, 'repaid' => 200, 'repaidNow' => 200, 'receivedNow' => 1_200], 1_000, 0, 0],
            'cut the year after, and what was over given back' => [['granted' => 1_000, 'received' => 1_200, 'spent' => 1_200, 'repaid' => 200, 'repaidNow' => 200, 'before' => 1_200], 0, 200, 0],
            'cut the year after, and only what was owed given back' => [['granted' => 900, 'received' => 1_200, 'spent' => 1_000, 'repaid' => 200, 'repaidNow' => 200, 'before' => 1_000], -100, 0, -100],
            'closed: nothing else is expected' => [['granted' => 1_000, 'received' => 700, 'spent' => 1_000, 'isClosed' => true, 'receivedInAll' => 700], 700, 0, 0],
            'closed since, once the rest came in' => [['granted' => 1_000, 'spent' => 1_000, 'isClosed' => true, 'receivedInAll' => 900], 900, 0, 900],
            'closed since, once a part was given back' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 1_000, 'isClosed' => true, 'receivedInAll' => 1_000, 'repaidInAll' => 200], 800, 0, -200],
            // What came in before the first year, or was to come in as it opened, is in its social fund
            'in the opening and not spent yet' => [['granted' => 1_000, 'received' => 1_000, 'already' => 1_000, 'before' => 1_000], 0, 0, 0],
            'in the opening and spent since: no income again' => [['granted' => 1_000, 'received' => 1_000, 'already' => 1_000, 'spent' => 300, 'before' => 1_000], 0, 0, 0],
            'in the opening and given back: a cost' => [['granted' => 1_000, 'received' => 1_000, 'already' => 1_000, 'spent' => 300, 'repaid' => 100, 'repaidNow' => 100, 'before' => 1_000], 0, 100, 0],
            'the rest came in since and is not spent' => [['granted' => 1_500, 'received' => 1_500, 'receivedNow' => 500, 'already' => 1_000, 'spent' => 300, 'before' => 1_000], 0, 0, -500],
            'the rest came in since and is spent' => [['granted' => 1_500, 'received' => 1_500, 'receivedNow' => 500, 'already' => 1_000, 'spent' => 1_200, 'before' => 1_000], 200, 0, -300],
            'more was spent before than came in: the rest is to be collected' => [['granted' => 1_000, 'received' => 600, 'already' => 600, 'spent' => 1_000, 'before' => 600], 400, 0, 400],
            'given back past what was owed: only what the opening had costs' => [['granted' => 1_500, 'received' => 1_500, 'already' => 1_000, 'spent' => 300, 'repaid' => 600, 'repaidNow' => 600, 'before' => 1_000], 0, 100, 0],
            'cut, with all of it in the opening: the rest is owed' => [['granted' => 800, 'received' => 1_000, 'already' => 1_000, 'spent' => 1_000, 'before' => 1_000], -200, 0, -200],
            'cut, and given back the year after' => [['granted' => 800, 'received' => 1_000, 'already' => 1_000, 'spent' => 1_000, 'repaid' => 200, 'repaidNow' => 200, 'before' => 800], 0, 0, 0],
            'cut and given back at once: a cost' => [['granted' => 800, 'received' => 1_000, 'already' => 1_000, 'spent' => 1_000, 'repaid' => 200, 'repaidNow' => 200, 'before' => 1_000], 0, 200, 0],
            'cut, and nothing of it had been spent: it was the opening that knew' => [['granted' => 800, 'received' => 1_000, 'already' => 1_000, 'before' => 1_000], 0, 0, 0],
            'cut, and a part of it had not been spent' => [['granted' => 600, 'received' => 1_000, 'already' => 1_000, 'spent' => 900, 'before' => 1_000], -300, 0, -300],
            'cut and given back the year after, closed since: this one knew' => [['granted' => 800, 'received' => 1_000, 'already' => 1_000, 'spent' => 1_000, 'isClosed' => true, 'receivedInAll' => 1_000, 'repaidInAll' => 200, 'before' => 1_000], -200, 0, -200],
            'cut, and what was cut given up' => [['granted' => 600, 'received' => 1_000, 'already' => 1_000, 'lost' => 400, 'spent' => 1_000, 'before' => 1_000], 0, 0, 0],
            'cut once closed: it is what came in' => [['granted' => 800, 'received' => 1_000, 'already' => 1_000, 'spent' => 1_000, 'isClosed' => true, 'receivedInAll' => 1_000, 'before' => 1_000], 0, 0, 0],
            // Of what was to come in as it opened, what was given up or settled for less
            'lost, with what it paid for spent already' => [['granted' => 1_000, 'received' => 400, 'already' => 400, 'lost' => 400, 'spent' => 400, 'before' => 400], 0, 0, 0],
            'lost, and nothing had been spent' => [['granted' => 1_000, 'received' => 400, 'already' => 400, 'lost' => 400, 'before' => 400], 0, 0, 0],
            'lost, and it came in after all' => [['granted' => 1_000, 'received' => 800, 'receivedNow' => 400, 'already' => 400, 'lost' => 400, 'spent' => 400, 'before' => 400], 400, 0, 0],
            'lost, and it came in after all with nothing spent: it is owed' => [['granted' => 1_000, 'received' => 800, 'receivedNow' => 400, 'already' => 400, 'lost' => 400, 'before' => 400], 0, 0, -400],
            'lost, and only the rest came in, spent' => [['granted' => 1_000, 'received' => 1_000, 'receivedNow' => 600, 'already' => 400, 'lost' => 400, 'spent' => 1_000, 'before' => 400], 600, 0, 0],
            'lost, and the rest is spent and still to come' => [['granted' => 1_000, 'received' => 400, 'already' => 400, 'lost' => 400, 'spent' => 1_000, 'before' => 400], 600, 0, 600],
            'lost, and the grant closed' => [['granted' => 1_000, 'received' => 400, 'already' => 400, 'lost' => 400, 'spent' => 400, 'isClosed' => true, 'before' => 400], 0, 0, 0],
            'lost, and closed once something else came in the year after' => [['granted' => 1_000, 'received' => 400, 'already' => 400, 'lost' => 400, 'spent' => 900, 'isClosed' => true, 'receivedInAll' => 500, 'before' => 400], 500, 0, 500],
            'closed with nothing else expected' => [['granted' => 1_000, 'received' => 600, 'already' => 600, 'spent' => 1_000, 'isClosed' => true, 'receivedInAll' => 600, 'before' => 600], 0, 0, 0],
        ];
    }

    /**
     * Whether it came in before the first year or since, the same is owed: with it in the opening, what
     * was not spent is there as something to be paid, and the rest is told of the grant
     */
    public function test_as_much_is_owed_of_what_came_in_before_as_of_what_came_in_since(): void
    {
        $steps = [0, 300, 700, 1_000, 1_200];
        $euros = static fn (int $amount): Money => Money::fromCents($amount * 100);
        $compared = 0;

        foreach ([600, 1_000] as $received) {
            foreach ($steps as $spent) {
                foreach ([300, 800, 1_000] as $granted) {
                    foreach ([0, 100, 500] as $repaid) {
                        foreach ([0, 100] as $repaidLater) {
                            foreach ([false, true] as $isClosed) {
                                $position = static fn (int $already): int => intdiv(new GrantRecognition(
                                    granted: $euros($granted), isGrantedByThen: true, isClosed: $isClosed, received: $euros($received), spent: $euros($spent), repaid: $euros($repaid),
                                    receivedInYear: $euros($received - $already), repaidInYear: $euros($repaid), receivedInAll: $euros($received), repaidInAll: $euros($repaid + $repaidLater),
                                    earnedBefore: $euros($already), already: $euros($already), lost: Money::zero(),
                                )->position()->cents, 100);
                                $since = $position(0);
                                // What is given back is what was owed first, and what had not been spent after it
                                $toBePaid = min(max(0, $received - $spent), max(0, -$since));

                                $this->assertSame($since, $position($received) - $toBePaid, "$received in, $spent spent, $granted granted, $repaid given back and $repaidLater later".($isClosed ? ', closed' : ''));
                                $compared++;
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame(360, $compared);
    }

    /**
     * @param  array<string, int|bool>  $data
     */
    #[DataProvider('cases')]
    public function test_what_counts_and_what_is_left(array $data, int $income, int $cost, int $position): void
    {
        $euros = static fn (string $key): Money => Money::fromCents((int) ($data[$key] ?? 0) * 100);

        $grant = new GrantRecognition(
            granted: $euros('granted'),
            isGrantedByThen: (bool) ($data['grantedByThen'] ?? true),
            isClosed: (bool) ($data['isClosed'] ?? false),
            received: $euros('received'),
            spent: $euros('spent'),
            repaid: $euros('repaid'),
            receivedInYear: $euros('receivedNow'),
            repaidInYear: $euros('repaidNow'),
            receivedInAll: $euros('receivedInAll'),
            repaidInAll: $euros('repaidInAll'),
            earnedBefore: $euros('before'),
            already: $euros('already'),
            lost: $euros('lost'),
        );

        $this->assertSame([$income, $cost, $position], array_map(
            static fn (Money $amount): int => intdiv($amount->cents, 100),
            [$grant->income(), $grant->repaidCost(), $grant->position()],
        ));
        // What it is income of less what it costs is what was earned since
        $this->assertSame($grant->earned()->minus($euros('before'))->cents, $grant->income()->minus($grant->repaidCost())->cents);
    }
}
