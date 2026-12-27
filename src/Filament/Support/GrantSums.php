<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Collection;
use Modules\Treasury\Application\DTOs\GrantFiguresDTO;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use WeakMap;

/**
 * The figures of the grants a page shows, as the service works them out: once for all the rows of a
 * list, and once for a page however many times they are asked while it is drawn
 */
final class GrantSums
{
    public static function of(TreasuryGrantModel $record, ?HasTable $list = null): GrantFiguresDTO
    {
        $known = self::known();

        if (! isset($known[$record])) {
            $rows = [$record];
            $shown = $list?->getTableRecords() ?? new Collection;
            foreach ($shown instanceof Collection ? $shown->all() : $shown->items() as $row) {
                if ($row instanceof TreasuryGrantModel) {
                    $rows[] = $row;
                }
            }
            $figures = app(GrantFiguresInterface::class)->ofEach(array_values(array_unique(array_map(static fn (TreasuryGrantModel $row): string => $row->id, $rows))));
            foreach ($rows as $row) {
                $known[$row] = $figures[$row->id];
            }
        }

        return $known[$record];
    }

    /**
     * Something of the grant changed: they are worked out again
     */
    public static function forget(TreasuryGrantModel $record): void
    {
        unset(self::known()[$record]);
    }

    /**
     * @return WeakMap<TreasuryGrantModel, GrantFiguresDTO>
     */
    private static function known(): WeakMap
    {
        /** @var WeakMap<TreasuryGrantModel, GrantFiguresDTO> $known */
        static $known = new WeakMap;

        return $known;
    }
}
