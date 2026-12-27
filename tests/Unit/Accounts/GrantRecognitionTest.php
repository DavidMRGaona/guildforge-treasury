<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Accounts;

use Modules\Treasury\Domain\ValueObjects\Accounts\GrantRecognition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Tests\Support\GrantOnPaper;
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
            // Closed with something neither spent nor given back: nobody waits for it
            'closed with something left: it is income' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 600, 'isClosed' => true, 'receivedInAll' => 1_000], 1_000, 0, 0],
            'closed with something left, owed in the year before' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 600, 'isClosed' => true, 'receivedInAll' => 1_000, 'before' => 600], 400, 0, 0],
            'open again, once it had counted: it is owed again' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 600, 'before' => 1_000], -400, 0, -400],
            'open again and given back: it costs what had counted' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 600, 'repaid' => 400, 'repaidNow' => 400, 'before' => 1_000], 0, 400, 0],
            'closed since, and a part given back later: only the rest is income' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 600, 'isClosed' => true, 'receivedInAll' => 1_000, 'repaidInAll' => 100], 900, 0, -100],
            'closed since, and a part spent later: only the rest is income' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 600, 'isClosed' => true, 'receivedInAll' => 1_000, 'spentInAll' => 900], 700, 0, -300],
            'closed since, and all of it spent later: nothing changes' => [['granted' => 1_000, 'received' => 1_000, 'spent' => 600, 'isClosed' => true, 'receivedInAll' => 1_000, 'spentInAll' => 1_000], 600, 0, -400],
            'closed since, and not come in yet: nothing is income' => [['granted' => 1_000, 'isClosed' => true, 'receivedInAll' => 1_000, 'spentInAll' => 600], 0, 0, 0],
            'closed with something left of the opening: it was in the social fund' => [['granted' => 1_000, 'received' => 1_000, 'already' => 1_000, 'spent' => 600, 'isClosed' => true, 'receivedInAll' => 1_000, 'before' => 1_000], 0, 0, 0],
            'closed with something left of the opening and of since' => [['granted' => 1_500, 'received' => 1_500, 'receivedNow' => 500, 'already' => 1_000, 'spent' => 300, 'isClosed' => true, 'receivedInAll' => 1_500, 'before' => 1_000], 500, 0, 0],
            'cut, and closed with nothing given back' => [['granted' => 600, 'received' => 1_000, 'spent' => 900, 'isClosed' => true, 'receivedInAll' => 1_000, 'before' => 600], 400, 0, 0],
            // What came in before the first year, or was to come in as it opened, is in its social fund
            'in the opening and not spent yet' => [['granted' => 1_000, 'received' => 1_000, 'already' => 1_000, 'before' => 1_000], 0, 0, 0],
            'in the opening and spent since: no income again' => [['granted' => 1_000, 'received' => 1_000, 'already' => 1_000, 'spent' => 300, 'before' => 1_000], 0, 0, 0],
            'in the opening and given back: a cost' => [['granted' => 1_000, 'received' => 1_000, 'already' => 1_000, 'spent' => 300, 'repaid' => 100, 'repaidNow' => 100, 'before' => 1_000], 0, 100, 0],
            'the rest came in since and is not spent' => [['granted' => 1_500, 'received' => 1_500, 'receivedNow' => 500, 'already' => 1_000, 'spent' => 300, 'before' => 1_000], 0, 0, -500],
            'the rest came in since and is spent' => [['granted' => 1_500, 'received' => 1_500, 'receivedNow' => 500, 'already' => 1_000, 'spent' => 1_200, 'before' => 1_000], 200, 0, -300],
            'more was spent before than came in: the rest is to be collected' => [['granted' => 1_000, 'received' => 600, 'already' => 600, 'spent' => 1_000, 'before' => 600], 400, 0, 400],
            'given back with more owed: what the opening had goes first, and costs' => [['granted' => 1_500, 'received' => 1_500, 'already' => 1_000, 'spent' => 300, 'repaid' => 600, 'repaidNow' => 600, 'before' => 1_000], 0, 600, -500],
            'given back past what the opening had: the rest was owed' => [['granted' => 1_500, 'received' => 1_500, 'already' => 1_000, 'spent' => 300, 'repaid' => 900, 'repaidNow' => 900, 'before' => 1_000], 0, 700, -300],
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
     * Three years of every kind, against the same grant followed by hand. It is given back before and
     * after less is granted, at once and in two times, with more money coming in between
     */
    public function test_three_years_are_as_followed_by_hand(): void
    {
        $compared = 0;
        // Of each year: what comes in, what is spent and what is given back
        $first = $this->yearsOf([0], [0, 300], [0, 100, 400]);
        $later = $this->yearsOf([0, 400], [0, 300], [0, 100, 400]);

        foreach ([[0, 0], [600, 300], [600, 600], [600, 1_000], [1_000, 0], [1_000, 600], [1_000, 900], [1_000, 1_200]] as [$before, $spent]) {
            // Less granted from the first year, from the second or from the third
            foreach ([[1_000, 1_000, 1_000], [800, 800, 800], [500, 500, 500], [1_000, 500, 500], [1_000, 800, 500], [1_000, 1_000, 500]] as $granted) {
                foreach ($first as $one) {
                    foreach ($later as $two) {
                        foreach ($later as $three) {
                            $years = [$one, $two, $three];

                            if ($this->givesBackMoreThanItHas($before, $years)) {
                                continue;
                            }

                            foreach ([false, true] as $isClosed) {
                                $this->compare($before, $spent, $granted, $years, [$isClosed, $isClosed, $isClosed]);
                                $compared += 3;
                            }

                            // Each year approved before the next one: closed, it opens again to give money back, and is closed for good or not
                            foreach ([[true, false, true], [true, true, false], [false, true, true]] as $closed) {
                                $this->compare($before, $spent, $granted, $years, $closed, areApproved: true);
                                $compared += 3;
                            }
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(50_000, $compared);
    }

    /**
     * @param  list<int>  $in
     * @param  list<int>  $out
     * @param  list<int>  $back
     * @return list<array{int, int, int}>
     */
    private function yearsOf(array $in, array $out, array $back): array
    {
        $years = [];

        foreach ($in as $comes) {
            foreach ($out as $spent) {
                foreach ($back as $given) {
                    $years[] = [$comes, $spent, $given];
                }
            }
        }

        return $years;
    }

    /**
     * @param  list<array{int, int, int}>  $years
     */
    private function givesBackMoreThanItHas(int $before, array $years): bool
    {
        foreach ($years as [$in, , $back]) {
            $before += $in - $back;

            if ($before < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $granted
     * @param  list<array{int, int, int}>  $years
     * @param  list<bool>  $closed  whether it was at the end of each year
     * @param  bool  $areApproved  whether each year was approved before anything of the next one was known
     */
    private function compare(int $before, int $spent, array $granted, array $years, array $closed, bool $areApproved = false): void
    {
        $euros = static fn (int $amount): Money => Money::fromCents($amount * 100);
        $paper = new GrantOnPaper($before, $spent);
        [$repaid, $position] = [0, 0];

        foreach ($years as $number => [$in, $out, $back]) {
            $isClosed = $closed[$number];
            // All that was known when the accounts of the year were made
            $known = $areApproved ? array_slice($years, 0, $number + 1) : $years;
            [$inAll, $backInAll] = [$before + array_sum(array_column($known, 0)), array_sum(array_column($known, 2))];
            $spentInAll = $spent + array_sum(array_column($known, 1));
            $inTheEnd = new GrantOnPaper($before, $spent);

            foreach ($known as [$laterIn, $laterOut, $laterBack]) {
                $inTheEnd->comesIn($laterIn);
                $inTheEnd->isSpent($laterOut);
                $inTheEnd->isGivenBack($laterBack, 0);
            }

            // As the accounts do: from where the ones of the year before left it
            $earnedBefore = $position + $paper->came - $repaid;
            $paper->granted = $granted[$number];
            $paper->comesIn($in);
            $paper->isSpent($out);
            $mayCost = $paper->isGivenBack($back, -$position);
            $repaid += $back;
            $told = new GrantRecognition(
                granted: $euros($granted[$number]), isGrantedByThen: true, isClosed: $isClosed, received: $euros($paper->came), spent: $euros($paper->spent), repaid: $euros($repaid),
                receivedInYear: $euros($in), repaidInYear: $euros($back), receivedInAll: $euros($inAll), repaidInAll: $euros($backInAll), spentInAll: $euros($spentInAll),
                earnedBefore: $euros($earnedBefore), already: $euros($before), lost: Money::zero(), lostInAll: Money::zero(),
            );
            $owed = $isClosed ? $paper->owedOnceClosed($inAll - $backInAll, $inTheEnd->leftSinceTheOpening()) : $paper->owed(null);
            $was = $position;
            $position = intdiv($told->position()->cents, 100);
            $case = json_encode(['before' => $before, 'spent' => $spent, 'granted' => $granted, 'years' => $years, 'closed' => $closed, 'approved' => $areApproved, 'year' => $number + 1]);

            // What the grant tells, and what is left of the opening, are all that is owed and no more
            if ($owed !== $paper->leftOfTheOpening - $position) {
                $this->fail("Owed $owed, with {$paper->leftOfTheOpening} of the opening, and told ".-$position.' in '.$case);
            }

            // Only what had been earned before, and is not any more, costs
            $lost = $earnedBefore - ($position + $paper->kept);

            if ($told->repaidCost()->cents !== max(0, min($lost, $mayCost)) * 100) {
                $this->fail('Another cost in '.$case);
            }

            // And the year earns or loses what changes of it, with what came in and went
            if ($told->income()->minus($told->repaidCost())->cents !== ($position - $was + $in - $back) * 100) {
                $this->fail('Another result in '.$case);
            }

            // What closing it lets go is what would be owed were it open, less what is owed all the same
            $ifOpen = max(0, $paper->owed(null) - $paper->leftOfTheOpening);

            if ($told->letGo()->cents !== ($isClosed ? max(0, $ifOpen - max(0, -$position)) * 100 : 0)) {
                $this->fail('Another amount let go in '.$case);
            }
        }

        // Closed, in the end it owes nothing: all that came in since the opening and stayed was income
        if ($closed[2] && $position !== 0) {
            $this->fail('Something is left of one closed: '.json_encode([$before, $spent, $granted, $years]));
        }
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
            spentInAll: $euros(isset($data['spentInAll']) ? 'spentInAll' : 'spent'),
            earnedBefore: $euros('before'),
            already: $euros('already'),
            lost: $euros('lost'),
            lostInAll: $euros('lost'),
        );

        $this->assertSame([$income, $cost, $position], array_map(
            static fn (Money $amount): int => intdiv($amount->cents, 100),
            [$grant->income(), $grant->repaidCost(), $grant->position()],
        ));
        // What it is income of less what it costs is what was earned since
        $this->assertSame($grant->earned()->minus($euros('before'))->cents, $grant->income()->minus($grant->repaidCost())->cents);
    }
}
