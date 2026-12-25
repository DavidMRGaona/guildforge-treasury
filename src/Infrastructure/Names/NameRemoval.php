<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Names;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\DTOs\NameRemovalDTO;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\NameRemovalRefusal;
use Modules\Treasury\Domain\Enums\NameTreatment;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\Exceptions\NameRemovalRefusedException;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

/**
 * Writes on the tables themselves: the services would refuse an approved year, and would keep in the
 * history the very name that goes. Only texts are written, at the place each was found.
 */
final readonly class NameRemoval implements NameRemovalInterface
{
    public function __construct(
        private NameSearchInterface $search,
        private ChangeLogInterface $changes,
        private GrantRemindersInterface $reminders,
        private TreasuryWriteLock $lock,
    ) {}

    public function remove(SearchedName $name, array $chosen, ?string $actorId): NameRemovalDTO
    {
        if ($chosen === []) {
            throw new InvalidArgumentException('Some text has to be chosen');
        }

        return DB::transaction(function () use ($name, $chosen, $actorId): NameRemovalDTO {
            $this->lock->acquire();
            $this->lockVouchers($name);
            $matches = $this->chosen($name, $chosen);
            $rows = [];

            foreach ($matches as $match) {
                $rows[$match->place->value][$match->recordId][] = $match;
            }

            foreach ($rows as $place => $records) {
                foreach ($records as $id => $found) {
                    $this->write(TextPlace::from($place), (string) $id, $found, $name);
                }
            }

            $years = $this->mark($rows);
            $this->tell($matches, $actorId);
            Log::info('A name was taken out of the treasury', ['actor_id' => $actorId, 'texts' => count($matches)]);

            return new NameRemovalDTO(count($matches), $years);
        });
    }

    /**
     * Whoever writes the vouchers of an entry only waits for that entry: it is held first, so nothing
     * of them goes into the history after it has been looked at
     */
    private function lockVouchers(SearchedName $name): void
    {
        $vouchers = array_map(
            static fn (NameMatchDTO $match): string => $match->recordId,
            array_filter($this->search->find([$name]), static fn (NameMatchDTO $match): bool => StoredTexts::table($match->place) === 'treasury_vouchers'),
        );

        foreach (array_chunk($vouchers, 500) as $ids) {
            DB::table('treasury_entries')
                ->whereIn('id', DB::table('treasury_vouchers')->whereIn('id', $ids)->whereNotNull('entry_id')->select('entry_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }
    }

    /**
     * @param  list<string>  $chosen
     * @return list<NameMatchDTO>
     */
    private function chosen(SearchedName $name, array $chosen): array
    {
        $found = [];

        foreach ($this->search->find([$name]) as $match) {
            $found[$match->key()] = $match;
        }

        $matches = [];

        foreach (array_unique($chosen) as $key) {
            $matches[] = $found[$key] ?? throw NameRemovalRefusedException::because(NameRemovalRefusal::ChangedMeanwhile);
        }

        if (array_any($matches, static fn (NameMatchDTO $match): bool => $match->place->treatment() === NameTreatment::ByHand)) {
            throw NameRemovalRefusedException::because(NameRemovalRefusal::ByHand);
        }

        return $matches;
    }

    /**
     * @param  list<NameMatchDTO>  $matches  of one stored value
     */
    private function write(TextPlace $place, string $id, array $matches, SearchedName $name): void
    {
        $column = StoredTexts::column($place);
        $row = DB::table(StoredTexts::table($place))->where('id', $id);

        if ($matches[0]->path !== []) {
            $row->update([$column => $this->rewritten((string) $row->value($column), $matches, $name)]);

            return;
        }

        $row->update([$column => $place->treatment() === NameTreatment::Emptied ? null : $this->without($place, $id, $matches[0]->text, $name)]);
    }

    /**
     * A stored list with only those texts changed: every figure stays as it was
     *
     * @param  list<NameMatchDTO>  $matches
     *
     * @throws JsonException
     */
    private function rewritten(string $stored, array $matches, SearchedName $name): string
    {
        /** @var array<array-key, mixed> $data */
        $data = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);

        foreach ($matches as $match) {
            $data = $match->path === [] ? $data : $this->put($data, $match->path, $name->replacedIn($match->text, $this->placeholder()));
        }

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  non-empty-list<int|string>  $path
     * @return array<array-key, mixed>
     */
    private function put(array $data, array $path, string $text): array
    {
        $key = $path[0];
        $deeper = array_slice($path, 1);
        $inside = $data[$key] ?? null;
        $data[$key] = $deeper === [] || ! is_array($inside) ? $text : $this->put($inside, $deeper, $text);

        return $data;
    }

    /**
     * As long as it may be, and called like no other where names tell things apart
     */
    private function without(TextPlace $place, string $id, string $text, SearchedName $name): string
    {
        $written = $name->replacedIn($text, $this->placeholder());
        $max = $place->maxLength();
        $short = static fn (string $text, int $less): string => $max === null ? $text : rtrim(mb_substr($text, 0, $max - $less));

        if (! $place->isUnique()) {
            return $short($written, 0);
        }

        $taken = DB::table(StoredTexts::table($place))->where('id', '!=', $id)->pluck(StoredTexts::column($place))
            ->map(static fn (mixed $other): string => mb_strtolower((string) $other))
            ->all();
        $unique = $short($written, 0);

        for ($number = 2; in_array(mb_strtolower($unique), $taken, true); $number++) {
            $unique = $short($written, mb_strlen(' '.$number)).' '.$number;
        }

        return $unique;
    }

    /**
     * The accounts of the closed years that do not read as they did say so
     *
     * @param  array<string, array<string, list<NameMatchDTO>>>  $rows
     */
    private function mark(array $rows): int
    {
        $ids = [];

        foreach ($rows as $place => $records) {
            if (StoredTexts::table(TextPlace::from($place)) === 'treasury_annual_accounts') {
                array_push($ids, ...array_keys($records));
            }
        }

        // The report of an open year is nothing anybody was shown yet
        return $ids === [] ? 0 : DB::table('treasury_annual_accounts')->whereIn('id', $ids)->whereNotNull('figures')->update(['names_removed_at' => now()]);
    }

    /**
     * Each thing says in its history that a name was taken out, once and without saying which. The
     * notices of a grant had its name written already.
     *
     * @param  list<NameMatchDTO>  $matches
     */
    private function tell(array $matches, ?string $actorId): void
    {
        $told = [];

        foreach ($matches as $match) {
            [$subject, $id] = $this->subjectOf($match);

            if ($subject instanceof ChangeSubject && $id !== null && ! isset($told[$subject->value.$id])) {
                $told[$subject->value.$id] = true;
                $this->changes->add($subject, $id, ChangeAction::NameRemoved, [], $actorId);
            }

            if ($match->place === TextPlace::GrantGranter || $match->place === TextPlace::GrantReference) {
                $this->reminders->forget($match->recordId);
            }
        }
    }

    /**
     * @return array{ChangeSubject|null, string|null} none for the catalogues and the payments, which have no history
     */
    private function subjectOf(NameMatchDTO $match): array
    {
        $table = StoredTexts::table($match->place);
        $of = static function (string ...$columns) use ($table, $match): ?string {
            $row = (array) DB::table($table)->where('id', $match->recordId)->first($columns);
            $ids = array_filter($row, is_string(...));

            return $ids === [] ? null : reset($ids);
        };

        return match ($table) {
            'treasury_entries' => [ChangeSubject::Entry, $match->recordId],
            // One that waits with its payment tells it in the entry it left
            'treasury_vouchers' => [ChangeSubject::Entry, $of('entry_id', 'left_entry_id')],
            'treasury_pendings' => [ChangeSubject::Pending, $match->recordId],
            'treasury_write_offs' => [ChangeSubject::Pending, $of('pending_id')],
            'treasury_activities' => [ChangeSubject::Activity, $match->recordId],
            'treasury_grants' => [ChangeSubject::Grant, $match->recordId],
            'treasury_annual_accounts' => [ChangeSubject::FiscalYear, $of('fiscal_year_id')],
            'treasury_budgets' => [ChangeSubject::Budget, $of('fiscal_year_id', 'activity_id')],
            'treasury_budget_lines' => $this->subjectOf(new NameMatchDTO(TextPlace::BudgetMinutes, (string) $of('budget_id'), '')),
            'treasury_balance_checks' => [ChangeSubject::BalanceCheck, $of('account_id')],
            'treasury_statement_lines' => [ChangeSubject::Statement, $of('account_id')],
            'treasury_changes' => [ChangeSubject::tryFrom((string) $of('subject_type')), $of('subject_id')],
            default => [null, null],
        };
    }

    private function placeholder(): string
    {
        return (string) __('treasury::personal_data.removal.placeholder');
    }
}
