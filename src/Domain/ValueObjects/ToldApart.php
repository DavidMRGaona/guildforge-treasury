<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

/**
 * How the history calls things that may share a name: two grants or two pendings called the same are
 * numbered, always in the same order, so changing one for the other reads as the change it is
 */
final readonly class ToldApart
{
    /**
     * @param  list<string>  $ids  those the change is about
     * @param  array<string, string>  $names  by id, of these and of others
     * @return array<string, string> of these alone, none of them twice
     */
    public static function names(array $ids, array $names): array
    {
        $names = array_intersect_key($names, array_flip($ids));
        ksort($names);
        $times = array_count_values($names);
        $told = [];

        foreach ($names as $id => $name) {
            $said = $name;

            // Never as another is called already
            for ($number = 1; $times[$name] > 1 && ($said === $name || in_array($said, [...$names, ...$told], true)); $number++) {
                $said = $name.' ('.$number.')';
            }

            $told[$id] = $said;
        }

        return $told;
    }
}
