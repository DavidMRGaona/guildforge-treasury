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
 * back since, alone or in one thing pending with money of another grant and a bill. What is still
 * pending and what both grants owe, together, are what is owed on paper.
 *
 * @phpstan-type Back array{repaid: int, settled: int}
 * @phpstan-type Of array{before: int, came: int, spent: int, granted: int, mine: int, repaid: int, in: int, back: int, settled: int, backs: list<Back>, paper: GrantOnPaper}
 * @phpstan-type Year array{pending: int, bill: int, isOdd: bool, a: Of, b: Of}
 */
final class GrantGivenBackTest extends TestCase
{
    private const array ALONE = ['nothing', 'a back 100', 'a back 300', 'a back 400 and 20 of interest', 'a cut to 500', 'a 400 come in', 'a spend 100', 'a undo the first', 'a undo a half of the first', 'a undo the last'];

    private const array SHARED = [...self::ALONE, 'a back 500', 'b back 100', 'b cut to 500', 'b undo the first', 'bill'];

    /** In which year each of the four steps happens */
    private const array CALENDARS = [[0, 1, 2, 3], [0, 0, 1, 2], [0, 1, 1, 2]];

    /**
     * @return iterable<string, array{int, int, int, int}> what had come in and been spent, and what else is in the same thing pending: of another
     *                                                     grant and of a bill
     */
    public static function openings(): iterable
    {
        yield 'a part of it spent' => [1_000, 600, 0, 0];
        yield 'most of it spent' => [1_000, 900, 0, 0];
        yield 'not all of it had come in' => [600, 300, 0, 0];
        yield 'with another grant' => [1_000, 600, 100, 0];
        yield 'with a bill' => [1_000, 600, 0, 100];
        yield 'less of it than of the rest' => [1_000, 900, 300, 100];
    }

    #[DataProvider('openings')]
    public function test_what_is_pending_and_what_the_grants_owe_are_what_is_owed(int $before, int $spent, int $ofAnother, int $bill): void
    {
        [$compared, $odd] = [0, 0];
        $steps = $ofAnother + $bill === 0 ? self::ALONE : self::SHARED;

        foreach ($ofAnother + $bill === 0 ? self::CALENDARS : [self::CALENDARS[1]] as $calendar) {
            foreach ($steps as $one) {
                foreach ($steps as $two) {
                    foreach ($steps as $three) {
                        foreach ($steps as $four) {
                            $years = $this->follow([$before, $spent, $ofAnother, $bill], [$one, $two, $three, $four], $calendar);

                            if ($years !== null) {
                                $this->compare($years, implode(', ', [$one, $two, $three, $four]).' in '.implode('', $calendar));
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
     * In cents: what is left of each, what is still pending and which grants settle it by giving money back
     */
    public function test_what_is_still_pending_of_a_grant_is_what_is_left_of_it_and_never_more_than_there_is(): void
    {
        $this->assertSame([], OpeningGivenBack::stillPendingOf([], [], []));
        $this->assertSame(['a' => 300, 'b' => 100], OpeningGivenBack::stillPendingOf(['a' => 300, 'b' => 100], ['x' => 500], ['x' => ['a', 'b']]));
        // More was settled of it than was left
        $this->assertSame(['a' => 0], OpeningGivenBack::stillPendingOf(['a' => -100], ['x' => 500], ['x' => ['a']]));
        // Something else took some of it, or nobody waits for it any more
        $this->assertSame(['a' => 200], OpeningGivenBack::stillPendingOf(['a' => 300], ['x' => 200], ['x' => ['a']]));
        $this->assertSame(['a' => 0], OpeningGivenBack::stillPendingOf(['a' => 300], ['x' => 0], ['x' => ['a']]));
        // Of the 150 only 120 are still pending: nobody says whose the 30 were
        $this->assertSame(['a' => 70, 'b' => 20], OpeningGivenBack::stillPendingOf(['a' => 100, 'b' => 50], ['x' => 120], ['x' => ['a', 'b']]));
        // In two things pending, it is no more than what is left of it
        $this->assertSame(['a' => 300], OpeningGivenBack::stillPendingOf(['a' => 300], ['x' => 200, 'y' => 250], ['x' => ['a'], 'y' => ['a']]));
        $this->assertSame(['a' => 250], OpeningGivenBack::stillPendingOf(['a' => 300], ['x' => 200, 'y' => 50], ['x' => ['a'], 'y' => ['a']]));
    }

    /**
     * Each year as the ledger leaves it, and as it is on paper; none when what is undone or paid is not
     * there. It is odd once a grant gives back more than it owes, or spends what is not left of it
     *
     * @param  array{int, int, int, int}  $opening
     * @param  list<string>  $steps
     * @param  list<int>  $calendar
     * @return list<Year>|null
     */
    private function follow(array $opening, array $steps, array $calendar): ?array
    {
        [$before, $spent, $ofAnother, $bill] = $opening;
        $now = ['pending' => $before - $spent + $ofAnother + $bill, 'bill' => $bill, 'isOdd' => false, 'a' => $this->opened($before, $spent), 'b' => $this->opened(1_000, 1_000 - $ofAnother)];
        $years = [];

        foreach ($steps as $number => $step) {
            if ($number > 0 && $calendar[$number] !== $calendar[$number - 1]) {
                $years[] = $this->ended($now);

                foreach (['a', 'b'] as $name) {
                    $now[$name] = [...$now[$name], 'in' => 0, 'back' => 0, 'settled' => 0];
                }
            }

            if ($step === 'bill') {
                if ($now['bill'] === 0) {
                    return null;
                }

                $now = [...$now, 'pending' => $now['pending'] - $now['bill'], 'bill' => 0];
            } elseif ($step !== 'nothing') {
                $name = $step[0] === 'a' ? 'a' : 'b';
                $does = $this->does($now[$name], substr($step, 2));

                if ($does === null) {
                    return null;
                }

                [$of, $settled, $isOdd] = $does;
                $now = [...$now, $name => $of, 'pending' => $now['pending'] - $settled, 'isOdd' => $now['isOdd'] || $isOdd];
            }
        }

        return [...$years, $this->ended($now)];
    }

    /**
     * @return Of
     */
    private function opened(int $before, int $spent): array
    {
        return ['before' => $before, 'came' => $before, 'spent' => $spent, 'granted' => 1_000, 'mine' => $before - $spent, 'repaid' => 0, 'in' => 0, 'back' => 0, 'settled' => 0, 'backs' => [], 'paper' => new GrantOnPaper($before, $spent)];
    }

    /**
     * @param  Year  $year
     * @return Year
     */
    private function ended(array $year): array
    {
        $year['a']['paper'] = clone $year['a']['paper'];
        $year['b']['paper'] = clone $year['b']['paper'];

        return $year;
    }

    /**
     * @param  Of  $of
     * @return array{Of, int, bool}|null the grant after it, what it settles of what is pending and whether it is odd
     */
    private function does(array $of, string $step): ?array
    {
        $paper = $of['paper'];

        if (str_starts_with($step, 'back')) {
            [$repaid, $interest] = [(int) substr($step, 5, 3), str_ends_with($step, 'interest') ? 20 : 0];

            if ($repaid > $paper->kept) {
                return null;
            }

            $isOdd = $repaid > $paper->owed(null);
            $settled = $of['mine'] === 0 ? 0 : $this->settled($repaid, $repaid + $interest, $of['mine']);
            $paper->isGivenBack($repaid, 0);

            return [$this->settling([...$of, 'repaid' => $of['repaid'] + $repaid, 'back' => $of['back'] + $repaid, 'settled' => $of['settled'] + $settled, 'backs' => [...$of['backs'], ['repaid' => $repaid, 'settled' => $settled]]], $settled), $settled, $isOdd];
        }

        if (str_starts_with($step, 'undo')) {
            $which = $step === 'undo the last' ? count($of['backs']) - 1 : 0;
            $back = $of['backs'][$which] ?? null;

            if ($back === null || $back['repaid'] === 0) {
                return null;
            }

            $undone = $step === 'undo a half of the first' ? intdiv($back['repaid'], 2) : $back['repaid'];
            $again = intdiv(SettledPending::undoneOf($this->euros($back['settled']), $this->euros($back['repaid']), $this->euros($undone))->cents, 100);
            $paper->isUndone($undone);
            $backs = $of['backs'];
            $backs[$which] = ['repaid' => $back['repaid'] - $undone, 'settled' => $back['settled'] - $again];

            return [$this->settling([...$of, 'repaid' => $of['repaid'] - $undone, 'back' => $of['back'] - $undone, 'settled' => $of['settled'] - $again, 'backs' => $backs], -$again), -$again, false];
        }

        if ($step === 'cut to 500') {
            $paper->granted = 500;

            return [[...$of, 'granted' => 500], 0, false];
        }

        if ($step === '400 come in') {
            $paper->comesIn(400);

            return [[...$of, 'came' => $of['came'] + 400, 'in' => $of['in'] + 400], 0, false];
        }

        $settled = min(100, $of['mine']);
        $paper->isSpent(100);

        return [$this->settling([...$of, 'spent' => $of['spent'] + 100], $settled), $settled, $settled < 100];
    }

    /**
     * @param  Of  $of
     * @return Of
     */
    private function settling(array $of, int $settled): array
    {
        return [...$of, 'mine' => $of['mine'] - $settled];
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
    private function compare(array $years, string $case): void
    {
        [$was, $wasClosed] = [['a' => 0, 'b' => 0], 0];
        $end = $years[count($years) - 1];
        $againInTheEnd = $this->stillPending($end);
        $kept = $end['a']['paper']->kept;
        $stays = max(0, $kept - $end['a']['paper']->spent) - $end['a']['mine'];

        foreach ($years as $number => $year) {
            $again = $this->stillPending($year);
            $in = $case.', year '.($number + 1);
            $shown = $year['pending'];

            foreach (['a', 'b'] as $name) {
                $of = $year[$name];
                $told = $this->grant($of, $was[$name], isClosed: false, end: $of, again: $again[$name] ?? 0, againInAll: $again[$name] ?? 0);
                $position = intdiv($told->position()->cents, 100);
                $shown -= $position;

                if ($told->income()->minus($told->repaidCost())->cents !== ($position - $was[$name] + $of['in'] - $of['back']) * 100) {
                    $this->fail("Another result: $in");
                }

                // Whatever settled what was pending is no cost, and undoing it no income
                if ($of['settled'] === $of['back'] && $position === $was[$name] && $of['in'] === 0 && ($told->income()->cents !== 0 || $told->repaidCost()->cents !== $of['settled'] * 100)) {
                    $this->fail("Told as income or as a cost: $in");
                }

                $was[$name] = $position;
            }

            $owed = $year['bill'] + $year['a']['paper']->owed(null) + $year['b']['paper']->owed(null);

            // At worst it says more than is owed, with something pending in sight to be given up
            if ($year['isOdd'] ? $shown < $owed : $shown !== $owed) {
                $this->fail("Owed $owed, and told $shown with {$year['pending']} pending: $in");
            }

            if ($end['isOdd']) {
                continue;
            }

            // Closed in the end, with every year still open: what stays is owed to nobody, and what is pending is
            // until somebody gives it up. Below zero, it is still to come in later
            $of = $year['a'];
            $told = $this->grant($of, $wasClosed, isClosed: true, end: $end['a'], again: $again['a'] ?? 0, againInAll: $againInTheEnd['a'] ?? 0);
            $wasClosed = intdiv($told->position()->cents, 100);
            $owed = $of['paper']->owed($kept);
            $owed = $owed < 0 ? $of['mine'] + $owed : max($of['mine'], $owed - max(0, $stays));

            if ($owed !== $of['mine'] - $wasClosed) {
                $this->fail("Closed, owed $owed, with {$of['mine']} of it pending, and told ".-$wasClosed.": $in");
            }
        }
    }

    /**
     * @param  Year  $year
     * @return array<string, int>
     */
    private function stillPending(array $year): array
    {
        $givers = array_values(array_filter(['a', 'b'], static fn (string $name): bool => $year[$name]['backs'] !== []));

        return OpeningGivenBack::stillPendingOf(['a' => $year['a']['mine'], 'b' => $year['b']['mine']], ['pending' => $year['pending']], $givers === [] ? [] : ['pending' => $givers]);
    }

    /**
     * @param  Of  $of
     * @param  Of  $end  how it is the last day that is known
     */
    private function grant(array $of, int $was, bool $isClosed, array $end, int $again, int $againInAll): GrantRecognition
    {
        return new GrantRecognition(
            granted: $this->euros($of['granted']), isGrantedByThen: true, isClosed: $isClosed, received: $this->euros($of['came']), spent: $this->euros($of['spent']), repaid: $this->euros($of['repaid']),
            receivedInYear: $this->euros($of['in']), repaidInYear: $this->euros($of['back']), receivedInAll: $this->euros($end['came']), repaidInAll: $this->euros($end['repaid']), spentInAll: $this->euros($end['spent']),
            earnedBefore: $this->euros($was + $of['came'] - $of['in'] - $of['repaid'] + $of['back']), already: $this->euros($of['before']), lost: Money::zero(), lostInAll: Money::zero(),
            givenBack: new OpeningGivenBack($this->euros($again), $this->euros($againInAll), $this->euros($of['settled'])),
        );
    }

    private function euros(int $amount): Money
    {
        return Money::fromCents($amount * 100);
    }
}
