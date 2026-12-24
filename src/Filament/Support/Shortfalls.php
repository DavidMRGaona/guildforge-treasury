<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use DateTimeImmutable;
use Filament\Notifications\Notification;
use Modules\Treasury\Application\DTOs\ShortfallDTO;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Entities\Entry;

/**
 * What the ledger leaves below zero and cannot be, told and never refused: entries are often
 * written out of order
 */
final class Shortfalls
{
    /**
     * @param  DateTimeImmutable|null  $until  the last day that is looked at; null for every one
     * @return list<string>
     */
    public static function all(?DateTimeImmutable $until = null): array
    {
        return array_map(self::tell(...), app(TreasuryBalancesInterface::class)->shortfalls($until));
    }

    /**
     * Once an entry is saved, about its accounts and its category alone, those it had included:
     * taken out of a cash box, an income may leave it short
     *
     * @param  list<string|null>  $before  the accounts and the category it had
     */
    public static function warnAbout(Entry $entry, array $before = []): void
    {
        foreach (app(TreasuryBalancesInterface::class)->shortfalls() as $shortfall) {
            if (in_array($shortfall->id, [$entry->accountId, $entry->toAccountId, $entry->categoryId, ...$before], true)) {
                Notification::make()->warning()->title(self::tell($shortfall))->body(TreasuryTexts::text('entries.shortfalls.why'))->persistent()->send();
            }
        }
    }

    private static function tell(ShortfallDTO $shortfall): string
    {
        return $shortfall->since instanceof DateTimeImmutable
            ? TreasuryTexts::text('entries.shortfalls.cash', ['name' => $shortfall->name, 'amount' => TreasuryTexts::money($shortfall->amount), 'day' => $shortfall->since->format('d/m/Y')])
            : TreasuryTexts::text('entries.shortfalls.equity', ['name' => $shortfall->name, 'amount' => TreasuryTexts::money($shortfall->amount)]);
    }
}
