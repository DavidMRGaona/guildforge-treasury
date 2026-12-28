<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * What became of something pending, for the view of amounts (`budget-table`)
 *
 * @phpstan-import-type Table from BudgetTables
 */
final class PendingTables
{
    /**
     * What was pending, what each entry settled of it, what was given up and what is left
     *
     * @return Table
     */
    public static function movements(TreasuryPendingModel $pending): array
    {
        $rows = [self::row(self::text('fields.amount'), [], $pending->amount_cents, isTotal: true)];

        foreach ($pending->entries()->with('fiscalYear')->get() as $entry) {
            $counted = abs($entry->effect_cents - $entry->settled_cents);
            $rows[] = self::row(
                $entry->occurred_on->format('d/m/Y').' · '.$entry->concept,
                array_filter([
                    $entry->fiscalYear->label,
                    // More or less than what was owed, or a reversal, which has its own sign. Of what was left of a
                    // grant, only its accounts say it
                    $counted === 0 || $pending->isLeftOfAGrant() ? null : self::text('movements.difference', ['amount' => TreasuryTexts::signedMoney(Money::fromCents($entry->effect_cents - $entry->settled_cents))]),
                ]),
                $pending->isReceivable() ? -$entry->settled_cents : $entry->settled_cents,
            );
        }

        foreach ($pending->writeOffs()->with(['fiscalYear', 'category'])->get() as $writeOff) {
            $rows[] = self::row(self::text('movements.write_off', ['reason' => $writeOff->reason]), [$writeOff->fiscalYear->label, $writeOff->category->name], -$writeOff->amount_cents);
        }

        $rows[] = self::row(self::text('fields.left'), [], $pending->left()->cents, isTotal: true);

        return ['name' => self::text('movements.name'), 'columns' => [['label' => self::text('fields.amount'), 'class' => '']], 'rows' => $rows];
    }

    /**
     * @param  array<string>  $notes
     * @return array{name: string, notes: list<array{text: string, class: string}>, cells: list<array{text: string, class: string}>, isTotal: bool}
     */
    private static function row(string $name, array $notes, int $cents, bool $isTotal = false): array
    {
        return [
            'name' => $name,
            'notes' => array_map(static fn (string $note): array => ['text' => $note, 'class' => ''], array_values($notes)),
            'cells' => [['text' => TreasuryTexts::money(Money::fromCents($cents)), 'class' => '']],
            'isTotal' => $isTotal,
        ];
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('pendings.'.$key, $replace);
    }
}
