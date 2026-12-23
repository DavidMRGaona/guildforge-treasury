<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;

/**
 * What the ledger has of a grant, for the view of amounts (`budget-table`)
 *
 * @phpstan-import-type Table from BudgetTables
 */
final class GrantTables
{
    /**
     * Each entry with the part of it that is of the grant: what came in, what was spent and what was
     * given back, by day, with what each adds up to
     *
     * @return Table
     */
    public static function shares(TreasuryGrantModel $grant): array
    {
        $shares = $grant->shares()->with(['entry.category', 'entry.fiscalYear'])->get()
            ->sortBy(static fn (TreasuryGrantShareModel $share): array => [$share->entry->occurred_on->format('Y-m-d'), $share->entry_id]);

        $rows = [];
        foreach (GrantShareKind::cases() as $kind) {
            $ofKind = $shares->where('kind', $kind->value);
            foreach ($ofKind as $share) {
                $notes = [self::cell(implode(' · ', array_filter([$share->entry->category?->name, $share->entry->fiscalYear->label])))];
                if ($share->amount_cents < $share->entry->amount_cents) {
                    $notes[] = self::cell(self::text('shares.part_of', ['amount' => self::money($share->entry->amount_cents)]));
                }
                $rows[] = [
                    'name' => $share->entry->occurred_on->format('d/m/Y').' · '.$share->entry->concept,
                    'notes' => $notes,
                    'cells' => [self::cell(self::money($share->counted_cents))],
                    'isTotal' => false,
                ];
            }
            if ($ofKind->isNotEmpty()) {
                $rows[] = ['name' => self::text('fields.'.$kind->value), 'notes' => [], 'cells' => [self::cell(self::money((int) $ofKind->sum('counted_cents')))], 'isTotal' => true];
            }
        }

        return ['name' => self::text('shares.entry'), 'columns' => [['label' => self::text('shares.amount'), 'class' => '']], 'rows' => $rows];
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
