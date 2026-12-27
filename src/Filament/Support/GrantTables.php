<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

/**
 * What the ledger has of a grant, for the view of amounts (`budget-table`)
 *
 * @phpstan-import-type Table from BudgetTables
 */
final class GrantTables
{
    /**
     * What came in, what was spent and what was given back, with what each adds up to: first what there
     * was before the first fiscal year, then each entry by day with the part of it that is of the grant
     *
     * @return Table
     */
    public static function shares(TreasuryGrantModel $grant): array
    {
        $shares = $grant->shares()->with(['entry.category', 'entry.fiscalYear'])->get();
        $before = [GrantShareKind::Received->value => $grant->received_before_cents, GrantShareKind::Spent->value => $grant->spent_before_cents];

        $rows = [];
        foreach (GrantShareKind::cases() as $kind) {
            $moved = [];
            foreach ($shares->where('kind', $kind->value) as $share) {
                $moved[] = [$share->entry, $share->counted_cents, $share->amount_cents < $share->entry->amount_cents ? self::text('shares.part_of', ['amount' => self::money($share->entry->amount_cents)]) : null];
            }
            foreach ($kind === GrantShareKind::Received ? self::collected($grant) : [] as $entry) {
                $moved[] = [$entry, $entry->effect_cents, self::text('shares.settles')];
            }
            usort($moved, static fn (array $one, array $other): int => [$one[0]->occurred_on->format('Y-m-d'), $one[0]->id] <=> [$other[0]->occurred_on->format('Y-m-d'), $other[0]->id]);

            $was = $before[$kind->value] ?? null;
            if ($was !== null) {
                $rows[] = self::row(GrantBeforeTexts::text($kind->value), $was);
            }
            foreach ($moved as [$entry, $cents, $note]) {
                $rows[] = self::row($entry->occurred_on->format('d/m/Y').' · '.$entry->concept, $cents, array_values(array_filter([implode(' · ', array_filter([$entry->category?->name, $entry->fiscalYear->label])), $note])));
            }
            if ($moved !== [] || $was !== null) {
                $rows[] = self::row(self::text('fields.'.$kind->value), (int) $was + array_sum(array_column($moved, 1)), isTotal: true);
            }
        }

        return ['name' => self::text('shares.entry'), 'columns' => [['label' => self::text('shares.amount'), 'class' => '']], 'rows' => $rows];
    }

    /**
     * Whether there is something of it to tell
     */
    public static function hasShares(TreasuryGrantModel $grant): bool
    {
        return $grant->shares->isNotEmpty() || $grant->received_before_cents !== null || $grant->spent_before_cents !== null || self::collectedOf($grant)->exists();
    }

    /**
     * What settles what the opening had to be collected of it
     *
     * @return Collection<int, TreasuryEntryModel>
     */
    private static function collected(TreasuryGrantModel $grant): Collection
    {
        return TreasuryEntryModel::query()
            ->with(['category', 'fiscalYear'])
            ->whereIn('id', self::collectedOf($grant)->select('entries.id'))
            ->get();
    }

    private static function collectedOf(TreasuryGrantModel $grant): Builder
    {
        return TreasuryEntryModel::collectedOfGrants()->where('pendings.grant_id', $grant->id);
    }

    /**
     * @param  list<string>  $notes
     * @return array{name: string, notes: list<array{text: string, class: string}>, cells: list<array{text: string, class: string}>, isTotal: bool}
     */
    private static function row(string $name, int $cents, array $notes = [], bool $isTotal = false): array
    {
        return ['name' => $name, 'notes' => array_map(self::cell(...), $notes), 'cells' => [self::cell(self::money($cents))], 'isTotal' => $isTotal];
    }

    /**
     * @return array{text: string, class: string}
     */
    private static function cell(string $text): array
    {
        return ['text' => $text, 'class' => ''];
    }

    private static function money(int $cents): string
    {
        return TreasuryTexts::money(Money::fromCents($cents));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.'.$key, $replace);
    }
}
