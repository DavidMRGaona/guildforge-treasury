<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Accounts;

use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantRecognition;
use Modules\Treasury\Domain\ValueObjects\Accounts\OpeningGivenBack;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SettledPending;
use Modules\Treasury\Tests\Support\GrantOnPaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What was left of a grant when the first year opened, said there as something to be paid and given
 * back since: what is still pending and what the grant owes, together, are what is owed on paper.
 *
 * @phpstan-type Back array{repaid: int, amount: int, settled: int}
 * @phpstan-type Year array{came: int, spent: int, granted: int, pending: int, repaid: int, in: int, back: int, settled: int, linked: bool, isOdd: bool, paper: GrantOnPaper}
 */
final class GrantGivenBackTest extends TestCase
{
    private const array STEPS = ['nothing', 'back 100', 'back 300', 'back 400 and 20 of interest', 'cut to 500', '400 come in', 'spend 100', 'undo the first', 'undo a half of the first', 'undo the last'];

    /** In which year each of the four steps happens */
    private const array CALENDARS = [[0, 1, 2, 3], [0, 0, 1, 2], [0, 1, 1, 2]];

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function openings(): iterable
    {
        yield 'a part of it spent' => [1_000, 600];
        yield 'most of it spent' => [1_000, 900];
        yield 'not all of it had come in' => [600, 300];
    }

    #[DataProvider('openings')]
    public function test_what_is_pending_and_what_the_grant_owes_are_what_is_owed(int $before, int $spent): void
    {
        [$compared, $odd] = [0, 0];

        foreach (self::CALENDARS as $calendar) {
            foreach (self::STEPS as $one) {
                foreach (self::STEPS as $two) {
                    foreach (self::STEPS as $three) {
                        foreach (self::STEPS as $four) {
                            $years = $this->follow($before, $spent, [$one, $two, $three, $four], $calendar);

                            if ($years !== null) {
                                $this->compare($before, $years, implode(', ', [$one, $two, $three, $four]).' in '.implode('', $calendar));
                                $compared++;
                                $odd += $years[count($years) - 1]['isOdd'] ? 1 : 0;
                            }
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(2_000, $compared - $odd);
        $this->assertGreaterThan(2_000, $odd);
    }

    /**
     * Each year as the ledger leaves it, and as it is on paper; none when what is undone is not there. It
     * is odd once somebody gives back more than is owed or with nothing pending left to choose, or spends
     * the money without choosing what was pending
     *
     * @param  list<string>  $steps
     * @param  list<int>  $calendar
     * @return list<Year>|null
     */
    private function follow(int $before, int $spent, array $steps, array $calendar): ?array
    {
        $paper = new GrantOnPaper($before, $spent);
        $now = ['came' => $before, 'spent' => $spent, 'granted' => 1_000, 'pending' => $before - $spent, 'repaid' => 0, 'in' => 0, 'back' => 0, 'settled' => 0, 'linked' => false, 'isOdd' => false];
        /** @var list<Back> $backs */
        $backs = [];
        $years = [];

        foreach ($steps as $number => $step) {
            if ($number > 0 && $calendar[$number] !== $calendar[$number - 1]) {
                $years[] = [...$now, 'paper' => clone $paper];
                $now = [...$now, 'in' => 0, 'back' => 0, 'settled' => 0];
            }

            if (str_starts_with($step, 'back')) {
                [$repaid, $interest] = [(int) substr($step, 5, 3), str_ends_with($step, 'interest') ? 20 : 0];

                if ($repaid > $paper->kept) {
                    return null;
                }

                $settled = $now['pending'] === 0 ? 0 : $this->settled($repaid, $repaid + $interest, $now['pending']);
                $isOdd = $repaid > $paper->owed(null);
                $paper->isGivenBack($repaid, 0);
                $backs[] = ['repaid' => $repaid, 'amount' => $repaid + $interest, 'settled' => $settled];
                $now = [...$now, 'repaid' => $now['repaid'] + $repaid, 'back' => $now['back'] + $repaid, 'pending' => $now['pending'] - $settled, 'settled' => $now['settled'] + $settled, 'linked' => $now['linked'] || $settled > 0, 'isOdd' => $now['isOdd'] || $isOdd];
            }

            if (str_starts_with($step, 'undo')) {
                $which = $step === 'undo the last' ? array_key_last($backs) : 0;
                $back = $backs[$which ?? 0] ?? null;

                if ($which === null || $back === null || $back['repaid'] === 0) {
                    return null;
                }

                $undone = $step === 'undo a half of the first' ? intdiv($back['repaid'], 2) : $back['repaid'];
                $again = intdiv(SettledPending::undoneOf($this->euros($back['settled']), $this->euros($back['repaid']), $this->euros($undone))->cents, 100);
                $paper->isUndone($undone);
                $backs[$which] = ['repaid' => $back['repaid'] - $undone, 'amount' => $back['amount'] - $undone, 'settled' => $back['settled'] - $again];
                $now = [...$now, 'repaid' => $now['repaid'] - $undone, 'back' => $now['back'] - $undone, 'pending' => $now['pending'] + $again, 'settled' => $now['settled'] - $again];
            }

            if ($step === 'cut to 500') {
                $paper->granted = 500;
                $now['granted'] = 500;
            }

            if ($step === '400 come in') {
                $paper->comesIn(400);
                $now = [...$now, 'came' => $now['came'] + 400, 'in' => $now['in'] + 400];
            }

            if ($step === 'spend 100') {
                $settled = min(100, $now['pending']);
                $paper->isSpent(100);
                $now = [...$now, 'spent' => $now['spent'] + 100, 'pending' => $now['pending'] - $settled, 'isOdd' => $now['isOdd'] || $settled < 100];
            }
        }

        return [...$years, [...$now, 'paper' => clone $paper]];
    }

    /**
     * What an entry that gives money back settles, as the ledger says
     */
    private function settled(int $repaid, int $amount, int $left): int
    {
        $grants = new GrantShareList([new GrantShare('grant', GrantShareKind::Repaid, $this->euros($repaid))]);

        return intdiv(SettledPending::amountOf(Entry::amountThatSettles($this->euros($amount), $grants), $this->euros($left), false)->cents, 100);
    }

    /**
     * @param  list<Year>  $years
     */
    private function compare(int $before, array $years, string $case): void
    {
        [$was, $wasClosed] = [0, 0];
        $end = $years[count($years) - 1];
        $kept = $end['paper']->kept;
        $stays = max(0, $end['paper']->kept - $end['paper']->spent) - $end['pending'];

        foreach ($years as $number => $year) {
            $told = $this->grant($before, $year, $was, isClosed: false, end: $year);
            $position = intdiv($told->position()->cents, 100);
            $in = $case.', year '.($number + 1);

            // At worst it says more than is owed, with something pending in sight to be given up
            if ($year['isOdd'] ? $year['paper']->owed(null) > $year['pending'] - $position : $year['paper']->owed(null) !== $year['pending'] - $position) {
                $this->fail("Owed {$year['paper']->owed(null)}, with {$year['pending']} pending, and told ".-$position.": $in");
            }

            if ($told->income()->minus($told->repaidCost())->cents !== ($position - $was + $year['in'] - $year['back']) * 100) {
                $this->fail("Another result: $in");
            }

            // Whatever settled what was pending is no cost, and undoing it no income
            if ($year['settled'] === $year['back'] && $position === $was && $year['in'] === 0 && ($told->income()->cents !== 0 || $told->repaidCost()->cents !== $year['settled'] * 100)) {
                $this->fail("Told as income or as a cost: $in");
            }

            $was = $position;

            if ($end['isOdd']) {
                continue;
            }

            // Closed in the end, with every year still open: what stays is owed to nobody, and what is pending is
            // until somebody gives it up. Below zero, it is still to come in later
            $told = $this->grant($before, $year, $wasClosed, isClosed: true, end: $end);
            $wasClosed = intdiv($told->position()->cents, 100);
            $owed = $year['paper']->owed($kept);
            $owed = $owed < 0 ? $year['pending'] + $owed : max($year['pending'], $owed - max(0, $stays));

            if ($owed !== $year['pending'] - $wasClosed) {
                $this->fail("Closed, owed $owed, with {$year['pending']} pending, and told ".-$wasClosed.": $in");
            }
        }
    }

    /**
     * @param  Year  $year
     * @param  Year  $end  the last one that is known
     */
    private function grant(int $before, array $year, int $was, bool $isClosed, array $end): GrantRecognition
    {
        return new GrantRecognition(
            granted: $this->euros($year['granted']), isGrantedByThen: true, isClosed: $isClosed, received: $this->euros($year['came']), spent: $this->euros($year['spent']), repaid: $this->euros($year['repaid']),
            receivedInYear: $this->euros($year['in']), repaidInYear: $this->euros($year['back']), receivedInAll: $this->euros($end['came']), repaidInAll: $this->euros($end['repaid']), spentInAll: $this->euros($end['spent']),
            earnedBefore: $this->euros($was + $year['came'] - $year['in'] - $year['repaid'] + $year['back']), already: $this->euros($before), lost: Money::zero(), lostInAll: Money::zero(),
            givenBack: new OpeningGivenBack($this->euros($year['linked'] ? $year['pending'] : 0), $this->euros($end['linked'] ? $end['pending'] : 0), $this->euros($year['settled'])),
        );
    }

    private function euros(int $amount): Money
    {
        return Money::fromCents($amount * 100);
    }
}
