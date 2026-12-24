<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use Closure;
use Modules\Treasury\Domain\Enums\StatementStanding;

/**
 * The movements of a file beside those imported already. No bank gives them a number, and two that
 * say the same may be two (two fees of one day), so they are counted: each one already imported
 * accounts for one of the file at most. What is left over is new, unless one already imported of the
 * same day and amount is left over too: then it may be that one told in another way, and somebody
 * has to say.
 */
final class StatementComparison
{
    /**
     * @param  list<KnownStatementLine>  $file
     * @param  list<KnownStatementLine>  $known
     * @return list<array{standing: StatementStanding, id: string|null, isSure: bool}> in the order of the file, with the one it is or
     *                                                                                 may be; sure when both say the same balance
     */
    public static function of(array $file, array $known): array
    {
        $found = [];

        // From the surest to the least, each time with what the one before left
        foreach ([
            [StatementStanding::Known, static fn (KnownStatementLine $line): string => self::key($line, $line->textKey, $line->balanceCents ?? 'none'), true],
            [StatementStanding::Known, static fn (KnownStatementLine $line): string => self::key($line, $line->textKey), false],
            [StatementStanding::Doubtful, static fn (KnownStatementLine $line): string => self::key($line), null],
        ] as [$standing, $keyOf, $sameBalance]) {
            self::pair($file, $known, $found, $standing, $keyOf, $sameBalance);
        }

        return array_map(static fn (int $index): array => $found[$index] ?? ['standing' => StatementStanding::New, 'id' => null, 'isSure' => true], array_keys($file));
    }

    /**
     * @param  list<KnownStatementLine>  $file
     * @param  array<int, KnownStatementLine>  $known  those not paired yet
     * @param  array<int, array{standing: StatementStanding, id: string|null, isSure: bool}>  $found
     * @param  Closure(KnownStatementLine): string  $keyOf
     * @param  bool|null  $sameBalance  false pairs only when one of the two does not say its balance
     */
    private static function pair(array $file, array &$known, array &$found, StatementStanding $standing, Closure $keyOf, ?bool $sameBalance): void
    {
        $byKey = [];

        foreach ($known as $index => $line) {
            $byKey[$keyOf($line)][] = $index;
        }

        foreach ($file as $index => $line) {
            if (isset($found[$index])) {
                continue;
            }

            $candidates = $byKey[$keyOf($line)] ?? [];
            $place = array_find_key($candidates, static fn (int $candidate): bool => $sameBalance !== false || $line->balanceCents === null || $known[$candidate]->balanceCents === null);

            if ($place !== null) {
                $found[$index] = ['standing' => $standing, 'id' => $known[$candidates[$place]]->id, 'isSure' => $sameBalance === true && $line->balanceCents !== null];
                unset($known[$candidates[$place]], $byKey[$keyOf($line)][$place]);
            }
        }
    }

    private static function key(KnownStatementLine $line, string|int ...$more): string
    {
        return implode('|', [$line->day, $line->cents, ...$more]);
    }
}
