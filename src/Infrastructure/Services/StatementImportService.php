<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use App\Application\Spreadsheets\Services\SpreadsheetRowReaderInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\StatementFileDTO;
use Modules\Treasury\Application\DTOs\StatementOutlineDTO;
use Modules\Treasury\Application\DTOs\StatementPreviewDTO;
use Modules\Treasury\Application\DTOs\StatementUndoDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\StatementImport;
use Modules\Treasury\Domain\Entities\StatementMatch;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Enums\StatementStanding;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementMatchRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Iban;
use Modules\Treasury\Domain\ValueObjects\KnownStatementLine;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Statement;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Domain\ValueObjects\StatementComparison;
use Modules\Treasury\Domain\ValueObjects\StatementMove;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Infrastructure\Statements\Norma43Account;
use Modules\Treasury\Infrastructure\Statements\Norma43File;
use Modules\Treasury\Infrastructure\Statements\OpenedStatement;
use Modules\Treasury\Infrastructure\Statements\SheetStatement;
use Modules\Treasury\Infrastructure\Statements\StatementTextKey;
use Throwable;

final readonly class StatementImportService implements StatementImportServiceInterface
{
    public function __construct(
        private StatementRepositoryInterface $statements,
        private AccountRepositoryInterface $accounts,
        private FiscalYearRepositoryInterface $years,
        private TreasurySettingsInterface $settings,
        private StatementMatchRepositoryInterface $matches,
        private StatementMatchServiceInterface $matching,
        private EntryRepositoryInterface $entries,
        private EntryServiceInterface $ledger,
        private ChangeLogInterface $changes,
        private SpreadsheetRowReaderInterface $sheets,
        private TimezoneServiceInterface $timezones,
        private TreasuryWriteLock $lock,
    ) {}

    public function refusal(string $accountId): ?StatementRefusal
    {
        $account = $this->account($accountId);

        return match (true) {
            $account->type !== AccountType::Bank => StatementRefusal::NotABank,
            $this->settings->current()->unclassifiedAccountId === $account->id => StatementRefusal::NotARealAccount,
            ! $account->isActive => StatementRefusal::AccountOff,
            ! $this->years->any() => StatementRefusal::NoFiscalYear,
            default => null,
        };
    }

    public function outline(StatementFileDTO $file): StatementOutlineDTO
    {
        $account = $this->account($file->accountId);
        $opened = OpenedStatement::at($file->path, $this->sheets);

        if ($opened->norma43 instanceof Norma43File) {
            $candidates = $this->candidates($account, $opened->norma43);
            $isKnown = $account->iban instanceof Iban && $candidates[0]->isOf($account->iban);

            return new StatementOutlineDTO($opened->format, fileAccounts: $isKnown ? [] : array_map(static fn (Norma43Account $candidate): string => $candidate->ending(), $candidates));
        }

        $sheet = $this->sheetOf($account, $opened);
        $remembered = $this->statements->columnsOf($account->id);
        $areRemembered = $remembered instanceof StatementColumns && $sheet->headerRowOf($remembered) !== null;
        $columns = $areRemembered ? $remembered : $sheet->proposal();
        $headers = [];

        foreach ($sheet->headerCandidates() as $row) {
            $headers[$row] = $sheet->headersIn($row);
        }

        return new StatementOutlineDTO($opened->format, $columns, $areRemembered, $headers, $columns instanceof StatementColumns ? $sheet->headerRowOf($columns) : null, $this->unknownIn($account, $sheet));
    }

    public function proposal(StatementFileDTO $file, int $headerRow): ?StatementColumns
    {
        return $this->sheetOf($this->account($file->accountId), OpenedStatement::at($file->path, $this->sheets))->proposalIn($headerRow);
    }

    public function preview(StatementFileDTO $file): StatementPreviewDTO
    {
        $this->refuse($this->refusal($file->accountId));
        [$opened, $statement] = $this->read($file);

        return $this->compare($file, $opened, $statement)['preview'];
    }

    public function import(StatementFileDTO $file, ?string $actorId): StatementPreviewDTO
    {
        // Read before anybody waits for it
        [$opened, $statement] = $this->read($file);

        $preview = DB::transaction(function () use ($file, $opened, $statement, $actorId): StatementPreviewDTO {
            // For itself: two people importing the same file do it one after the other
            $this->lock->acquire();
            $this->refuse($this->refusal($file->accountId));
            ['preview' => $preview, 'lines' => $lines] = $this->compare($file, $opened, $statement);
            $this->refuse($lines === [] ? StatementRefusal::NothingNew : null);

            $import = new StatementImport(Str::uuid7()->toString(), $file->accountId, $opened->format, $statement->from, $statement->to, $statement->opening, $statement->closing, $actorId);
            $this->statements->add($import, $lines);

            if ($opened->sheet instanceof SheetStatement && $file->columns instanceof StatementColumns) {
                $this->statements->saveColumns($file->accountId, $file->columns);
            }

            $this->changes->add(ChangeSubject::Statement, $file->accountId, ChangeAction::Created, $import->changes($this->account($file->accountId)->name->value, count($lines)), $actorId);

            return $preview;
        });

        try {
            // Once the import is kept, so it never costs it: what is not matched now is tried again every night
            return $preview->withMatched($this->matching->matchFees($file->accountId));
        } catch (Throwable $exception) {
            report($exception);

            return $preview;
        }
    }

    public function undoing(string $importId): StatementUndoDTO
    {
        $this->statements->findImport($importId) ?? throw StatementNotFoundException::withId($importId);
        $counts = $this->statements->countsOf($importId);
        $matches = $this->matches->ofImport($importId);
        $entered = array_filter($matches, static fn (StatementMatch $match): bool => $match->isEntered);
        $matched = array_unique(array_map(static fn (StatementMatch $match): string => $match->lineId, array_filter($matches, static fn (StatementMatch $match): bool => ! $match->isEntered)));
        $back = $this->statements->repeatedIn($importId);

        return new StatementUndoDTO($counts['lines'], $counts['discarded'], count($matched), count($entered), count($back), hash('sha256', serialize([
            $this->statements->stateOf($importId),
            $back,
            array_map(static fn (StatementMatch $match): string => $match->id, $matches),
            array_values(array_map(fn (StatementMatch $match): ?string => $this->entries->find($match->entryId)?->fingerprint(), $entered)),
        ])));
    }

    public function undo(string $importId, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($importId, $read, $actorId): void {
            $this->lock->acquire();
            $import = $this->statements->lockImport($importId) ?? throw StatementNotFoundException::withId($importId);
            $undoing = $this->undoing($importId);
            $this->refuse(hash_equals($undoing->fingerprint, $read) ? null : StatementRefusal::ChangedMeanwhile);
            $statusOf = fn (DateTimeImmutable $day): ?FiscalYearStatus => $this->years->containing($day)?->status;
            // It could never be imported again
            $this->refuse(array_any($this->statements->daysOf($importId), static fn (DateTimeImmutable $day): bool => $statusOf($day) === FiscalYearStatus::Approved) ? StatementRefusal::ApprovedYear : null);
            // Closed, it keeps what was looked at in it until it is reopened
            $this->refuse(array_all($this->statements->matchedDaysOf($importId), static fn (DateTimeImmutable $day): bool => $statusOf($day) === FiscalYearStatus::Open) ? null : StatementRefusal::SettledInClosedYear);

            foreach ($this->matches->ofImport($importId) as $match) {
                $this->undoMatch($match, $actorId);
            }

            // The only one left of each is no repetition any more
            foreach ($this->statements->lockLines($this->statements->repeatedIn($importId)) as $line) {
                $line->recover();
                $this->statements->saveLine($line);
            }

            $this->statements->deleteImport($importId);
            $this->changes->add(ChangeSubject::Statement, $import->accountId, ChangeAction::Deleted, $import->changes($this->account($import->accountId)->name->value, $undoing->lines, isUndone: true), $actorId);
        });
    }

    /**
     * The entry written from a line goes with it; one that was there already stays, and its history
     * says it goes with the bank no more
     */
    private function undoMatch(StatementMatch $match, ?string $actorId): void
    {
        $entry = $this->entries->lock($match->entryId);

        if (! $entry instanceof Entry) {
            return;
        }

        if (! $match->isEntered) {
            $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::Unmatched, [new FieldChange('statement_on', $this->statements->findLine($match->lineId)?->on->format('Y-m-d'), null)], $actorId);

            return;
        }

        try {
            $this->ledger->delete($entry->id, $entry->fingerprint(), $actorId);
        } catch (EntryRefusedException) {
            // All of it or nothing
            throw StatementRefusedException::because(StatementRefusal::EntryStays, $entry->concept);
        }
    }

    /**
     * @return array{OpenedStatement, Statement}
     */
    private function read(StatementFileDTO $file): array
    {
        $account = $this->account($file->accountId);
        $opened = OpenedStatement::at($file->path, $this->sheets);
        $statement = $opened->norma43 instanceof Norma43File
            ? $this->accountOf($account, $opened->norma43, $file->fileAccount)->statement()
            : $this->readSheet($account, $opened, $file);

        if (count($statement->moves) > self::MAX_LINES) {
            throw StatementUnreadableException::because(StatementProblem::TooMany);
        }

        return [$opened, $statement];
    }

    private function readSheet(Account $account, OpenedStatement $opened, StatementFileDTO $file): Statement
    {
        $sheet = $this->sheetOf($account, $opened);
        $unknown = $this->unknownIn($account, $sheet);
        // Of an account that is not known: somebody has to say it is this one
        $this->refuse($unknown === [] || isset($unknown[$file->fileAccount ?? -1]) ? null : StatementRefusal::UnknownAccount);
        $chosen = $file->columns;
        $columns = $chosen ?? $this->statements->columnsOf($account->id);

        // The bank changed them, or nobody has chosen them yet: never guessed
        return $columns instanceof StatementColumns && ($chosen instanceof StatementColumns || $sheet->headerRowOf($columns) !== null)
            ? $sheet->read($columns)
            : throw StatementRefusedException::because(StatementRefusal::ColumnsNeeded);
    }

    /**
     * The sheet, unless what is written above its table says it is of another account
     */
    private function sheetOf(Account $account, OpenedStatement $opened): SheetStatement
    {
        $sheet = $opened->sheet ?? throw StatementUnreadableException::because(StatementProblem::Empty);
        $written = array_map(static fn (Iban $iban): string => $iban->value, $sheet->ibans());

        if ($written !== [] && ! in_array($account->iban?->value, $written, true)) {
            foreach ($this->accounts->all() as $other) {
                if (in_array($other->iban?->value, $written, true)) {
                    throw StatementRefusedException::because(StatementRefusal::OtherAccount, $other->name->value);
                }
            }
        }

        return $sheet;
    }

    /**
     * The accounts a sheet says it is of when none is this one
     *
     * @return list<string> their last digits
     */
    private function unknownIn(Account $account, SheetStatement $sheet): array
    {
        $written = array_map(static fn (Iban $iban): string => $iban->value, $sheet->ibans());

        return in_array($account->iban?->value, $written, true)
            ? []
            : array_values(array_map(static fn (string $iban): string => substr($iban, -4), array_unique($written)));
    }

    /**
     * The one of the file that is this one; another only when somebody has said which
     */
    private function accountOf(Account $account, Norma43File $file, ?int $chosen): Norma43Account
    {
        $candidates = $this->candidates($account, $file);

        return $account->iban instanceof Iban && $candidates[0]->isOf($account->iban)
            ? $candidates[0]
            : $candidates[$chosen ?? -1] ?? throw StatementRefusedException::because(StatementRefusal::UnknownAccount);
    }

    /**
     * Those of the file it may be: the one with its IBAN alone, or else those of no other account
     *
     * @return non-empty-list<Norma43Account>
     */
    private function candidates(Account $account, Norma43File $file): array
    {
        $own = $account->iban instanceof Iban ? array_find($file->accounts, static fn (Norma43Account $candidate): bool => $candidate->isOf($account->iban)) : null;

        if ($own instanceof Norma43Account) {
            return [$own];
        }

        $others = array_filter($this->accounts->all(), static fn (Account $other): bool => $other->id !== $account->id && $other->iban instanceof Iban);
        $ownerOf = static fn (Norma43Account $candidate): ?Account => array_find($others, static fn (Account $other): bool => $other->iban instanceof Iban && $candidate->isOf($other->iban));
        $unknown = array_values(array_filter($file->accounts, static fn (Norma43Account $candidate): bool => ! $ownerOf($candidate) instanceof Account));

        return $unknown === []
            ? throw StatementRefusedException::because(StatementRefusal::OtherAccount, $ownerOf($file->accounts[0])?->name->value)
            : $unknown;
    }

    /**
     * What a statement adds to what there is now
     *
     * @return array{preview: StatementPreviewDTO, lines: list<array{move: StatementMove, textKey: string, repeatsId: string|null}>}
     */
    private function compare(StatementFileDTO $file, OpenedStatement $opened, Statement $statement): array
    {
        $left = ['before' => 0, 'approved' => 0, 'later' => 0];
        $places = [];
        $blocked = [];
        $moves = [];
        $years = array_values(TreasuryFiscalYearModel::query()->orderBy('position')->get()->all());

        foreach ($statement->moves as $move) {
            $place = $places[$move->on->format('Y-m-d')] ??= $this->placeOf($move->on, $years);

            if (isset($left[$place])) {
                $left[$place]++;
            } else {
                $moves[] = $move;
                $blocked[$move->row] = $place === 'closed';
            }
        }

        // By the days of the movements, which may be out of those the header says
        $days = array_map(static fn (StatementMove $move): DateTimeImmutable => $move->on, $moves);
        $keys = array_map(static fn (StatementMove $move): string => StatementTextKey::of($move->text), $moves);
        $compared = StatementComparison::of(
            array_map(static fn (StatementMove $move, string $key): KnownStatementLine => new KnownStatementLine('', $move->on->format('Y-m-d'), $move->amount->cents, $key, $move->balance?->cents), $moves, $keys),
            $days === [] ? [] : $this->statements->knownBetween($file->accountId, min($days), max($days)),
        );
        [$lines, $doubtful, $unsure, $known] = [[], [], [], 0];
        // Where a file made up of the last movements may cut a day in two
        $edges = array_map(static fn (?StatementMove $move): ?string => $move?->on->format('Y-m-d'), [array_first($statement->moves), array_last($statement->moves)]);

        foreach ($moves as $index => $move) {
            $standing = $compared[$index]['standing'];

            if ($standing === StatementStanding::Known) {
                $known++;

                if (! $compared[$index]['isSure'] && in_array($move->on->format('Y-m-d'), $edges, true)) {
                    $unsure[] = $move;
                }

                if (! in_array($move->row, $file->others, true)) {
                    continue;
                }
            }

            if ($standing === StatementStanding::Doubtful) {
                $doubtful[] = $move;
            }

            $lines[] = ['move' => $move, 'textKey' => $keys[$index], 'repeatsId' => $standing === StatementStanding::Doubtful ? $compared[$index]['id'] : null];
        }

        return ['lines' => $lines, 'preview' => new StatementPreviewDTO(
            format: $opened->format,
            from: $statement->from,
            to: $statement->to,
            new: count($lines),
            doubtful: $doubtful,
            known: $known,
            unsure: $unsure,
            beforeStart: $left['before'],
            approved: $left['approved'],
            later: $left['later'],
            blocked: count(array_filter($lines, static fn (array $line): bool => $blocked[$line['move']->row])),
            opening: $statement->opening,
            closing: $statement->closing,
            gap: $this->gapBefore($file->accountId, $statement),
            notices: [...$opened->norma43->notices ?? [], ...$statement->notices],
            passedOver: $statement->passedOver,
        )];
    }

    /**
     * Whether the year of a day takes entries now, may take them again or never will
     *
     * @param  list<TreasuryFiscalYearModel>  $years  in their order
     */
    private function placeOf(DateTimeImmutable $day, array $years): string
    {
        $written = $day->format('Y-m-d');

        if ($years === [] || $written < $years[0]->starts_on->format('Y-m-d')) {
            return 'before';
        }

        // Calendar days compared as written: today is the display zone's
        if ($written > $this->timezones->today()->format('Y-m-d')) {
            return 'later';
        }

        $year = array_find($years, static fn (TreasuryFiscalYearModel $year): bool => $year->starts_on->format('Y-m-d') <= $written && $written <= $year->ends_on->format('Y-m-d'));

        return match ($year?->status) {
            FiscalYearStatus::Approved->value => 'approved',
            FiscalYearStatus::Closed->value => 'closed',
            default => 'open',
        };
    }

    /**
     * What is missing between the last statement and this one, when both say their balance: the bank
     * gives as the first balance the one the statement before ended with
     */
    private function gapBefore(string $accountId, Statement $statement): ?Money
    {
        // Between one that goes on past that day and this one there is nothing to miss
        if (! $statement->opening instanceof Money || $this->statements->anyAcross($accountId, $statement->from)) {
            return null;
        }

        $before = $this->statements->lastEndingBefore($accountId, $statement->from)?->closing;
        $gap = $before instanceof Money ? $statement->opening->minus($before) : null;

        return $gap?->cents === 0 ? null : $gap;
    }

    private function account(string $id): Account
    {
        return $this->accounts->find($id) ?? throw AccountNotFoundException::withId($id);
    }

    private function refuse(?StatementRefusal $refusal): void
    {
        if ($refusal instanceof StatementRefusal) {
            throw StatementRefusedException::because($refusal);
        }
    }
}
