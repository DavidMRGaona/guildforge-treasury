<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Names;

use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\Exceptions\UnreadableTextException;
use Modules\Treasury\Domain\ValueObjects\SearchedName;

/**
 * Reads the texts and compares them here: no database tells names apart by whole words whatever
 * their accents, nor looks inside a stored list, in the same way as the others
 */
final class NameSearch implements NameSearchInterface
{
    private const int AT_ONCE = 1_000;

    public function find(array $names): array
    {
        $found = [];

        foreach ($names === [] ? [] : TextPlace::cases() as $place) {
            array_push($found, ...$this->findIn($place, $names));
        }

        return $found;
    }

    /**
     * @param  list<SearchedName>  $names
     * @return list<NameMatchDTO>
     */
    private function findIn(TextPlace $place, array $names): array
    {
        $column = StoredTexts::column($place);
        $found = [];

        foreach (DB::table(StoredTexts::table($place))->select(['id', $column])->whereNotNull($column)->lazyById(self::AT_ONCE) as $row) {
            foreach (StoredTexts::in($place, (string) $row->{$column}) as ['text' => $text, 'path' => $path]) {
                try {
                    if (array_any($names, static fn (SearchedName $name): bool => $name->isIn($text))) {
                        $found[] = new NameMatchDTO($place, (string) $row->id, $text, $path);
                    }
                } catch (UnreadableTextException) {
                    // One that cannot be looked into leaves the others to be found, and is told to be looked at
                    $found[] = new NameMatchDTO($place, (string) $row->id, $text, $path, isUnreadable: true);
                }
            }
        }

        return $found;
    }
}
