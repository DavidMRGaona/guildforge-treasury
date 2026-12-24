<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use Modules\Treasury\Domain\Enums\StatementNotice;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Statement;

/**
 * «Información normalizada de cuenta corriente», notebook 43 of the Spanish banks (AEB, CECA and
 * UNACC, June 2012): a text of records of 80 characters. Per account, a header (11), a record per
 * movement (22), up to five with its text (23), at most one with its amount in another currency
 * (24, «sin valor contable») and an end with its totals (33); and the end of the file (88).
 *
 * The day of a movement is its «fecha de operación», which the notebook defines as the one it was
 * entered in the account; the value date only counts for interests.
 */
final readonly class Norma43File
{
    private const int RECORD_LENGTH = 80;

    /** Letters of Spanish texts, in upper and lower case, in each encoding of one byte */
    private const string LETTERS_CP850 = "\xA0\x82\xA1\xA2\xA3\xA4\xA5\xB5\x90\xD6\x81\x9A\x87\x80\xA7\xA6";

    private const string LETTERS_WINDOWS = "\xE1\xED\xF3\xFA\xF1\xD1\xC1\xC9\xCD\xD3\xDA\xFC\xDC\xE7\xC7\xBA\xAA";

    /**
     * @param  non-empty-list<Norma43Account>  $accounts  each once, in the order of the file
     * @param  list<StatementNotice>  $notices
     */
    private function __construct(public array $accounts, public array $notices) {}

    /**
     * Told by its content, never by its name: a header of account, after one of file if any
     */
    public static function isOne(#[\SensitiveParameter] string $contents): bool
    {
        return preg_match('/\A(?:\xEF\xBB\xBF)?\s*(?:00\d{10}[^\r\n]{0,68}(?:\r\n|\n|\r))?11\d{18}\d{12}[12]\d{17}/', $contents) === 1;
    }

    /**
     * @throws StatementUnreadableException
     */
    public static function read(#[\SensitiveParameter] string $contents): self
    {
        /** @var list<Norma43Account> $accounts */
        $accounts = [];
        $open = null;
        $records = 0;
        $counted = null;

        foreach (self::records($contents) as $row => $record) {
            $code = mb_substr($record, 0, 2);
            $isExpected = match ($code) {
                '00' => $records === 0,
                '11', '88' => ! $open instanceof Norma43Records && $counted === null,
                '22', '33' => $open instanceof Norma43Records,
                '23', '24' => $open instanceof Norma43Records && $open->hasMoves(),
                default => false,
            };

            if (! $isExpected) {
                throw StatementUnreadableException::because(StatementProblem::Record, $row);
            }

            match ($code) {
                '11' => $open = new Norma43Records($record, $row),
                '22' => $open?->addMove($record, $row),
                '23' => $open?->addText($record),
                default => null,
            };

            if ($code === '33' && $open instanceof Norma43Records) {
                $accounts = self::with($accounts, $open->close($record, $row));
                $open = null;
            }

            if ($code === '88') {
                $counted = Norma43Records::digits($record, 21, 6, $row);
            } elseif ($code !== '00') {
                $records++;
            }
        }

        if ($open instanceof Norma43Records) {
            throw StatementUnreadableException::because(StatementProblem::Cut);
        }

        if ($accounts === []) {
            throw StatementUnreadableException::because(StatementProblem::Empty);
        }

        // The notebook leaves the last record out of its count; some banks count it
        return new self($accounts, $counted !== null && in_array((int) $counted - $records, [0, 1], true) ? [] : [StatementNotice::RecordCount]);
    }

    public static function join(Statement $first, Statement $next): Statement
    {
        $follows = $first->closing?->cents === $next->opening?->cents;

        return new Statement(
            from: min($first->from, $next->from),
            to: max($first->to, $next->to),
            moves: [...$first->moves, ...$next->moves],
            opening: $first->opening,
            closing: $follows ? $next->closing : null,
            notices: $follows ? $first->notices : [StatementNotice::Balances],
        );
    }

    /**
     * @param  list<Norma43Account>  $accounts
     * @return non-empty-list<Norma43Account>
     */
    private static function with(array $accounts, Norma43Account $next): array
    {
        foreach ($accounts as $index => $account) {
            if ($account->isSameAs($next)) {
                $accounts[$index] = $account->followedBy($next);

                return $accounts;
            }
        }

        return [...$accounts, $next];
    }

    /**
     * @return array<int, string> the records with something, by their line, whole
     */
    private static function records(#[\SensitiveParameter] string $contents): array
    {
        // The mark old programs leave at the end, and a file with no breaks between its records
        $text = rtrim(self::decode($contents), "\x1A");
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        $written = array_filter($lines, static fn (string $line): bool => trim($line, " \x1A") !== '');
        $lines = count($written) === 1 ? mb_str_split(array_first($written), self::RECORD_LENGTH) : $lines;
        $records = [];

        foreach ($lines as $index => $line) {
            if (trim($line, " \x1A") !== '') {
                // Some programs leave out the spaces at the end
                $records[$index + 1] = mb_str_pad($line, self::RECORD_LENGTH);
            }
        }

        return $records;
    }

    /**
     * The notebook asks for the page 850 of MS-DOS, and today's banks also write Windows' or UTF-8:
     * places are characters, so it is decoded before anything is read of it
     */
    private static function decode(#[\SensitiveParameter] string $contents): string
    {
        $contents = str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;

        if (mb_check_encoding($contents, 'UTF-8')) {
            return $contents;
        }

        $counts = count_chars($contents, 1);
        $lettersOf = static fn (string $letters): int => array_sum(array_intersect_key($counts, array_flip(array_map(ord(...), str_split($letters)))));

        // The one letter both write, é in Windows' and Ú in the other, is told by those beside it
        $small = (int) preg_match_all('/[a-z]\xE9|\xE9[a-z]/', $contents);

        return mb_convert_encoding($contents, 'UTF-8', $lettersOf(self::LETTERS_WINDOWS) + $small > $lettersOf(self::LETTERS_CP850) ? 'Windows-1252' : 'CP850');
    }
}
