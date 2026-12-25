<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Names;

use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\ValueObjects\SearchedName;

/**
 * What a text says once a name is out of it. Nothing but the name is ever lost: where the mark that
 * takes its place does not fit, a shorter one does, and where not even that fits nothing is written.
 */
final class NameRewriter
{
    /** Never longer than a name of three letters */
    public const string SHORT_MARK = '[…]';

    /**
     * @return string|null null when no mark fits
     */
    public function rewritten(NameMatchDTO $match, SearchedName $name): ?string
    {
        // Inside a stored list there is always room
        $max = $match->path === [] ? $match->place->maxLength() : null;
        $taken = $match->place->isUnique() ? $this->taken($match->place, $match->recordId) : [];

        foreach ([(string) __('treasury::personal_data.removal.placeholder'), self::SHORT_MARK] as $mark) {
            $written = $this->unlike($name->replacedIn($match->text, $mark), $taken);

            if ($max === null || mb_strlen($written) <= $max) {
                return $written;
            }
        }

        return null;
    }

    /**
     * Where names tell things apart, no two are called the same, whatever their capitals
     *
     * @param  list<string>  $taken
     */
    private function unlike(string $written, array $taken): string
    {
        $unique = $written;

        for ($number = 2; in_array(mb_strtolower($unique), $taken, true); $number++) {
            $unique = $written.' '.$number;
        }

        return $unique;
    }

    /**
     * @return list<string>
     */
    private function taken(TextPlace $place, string $id): array
    {
        return array_values(DB::table(StoredTexts::table($place))->where('id', '!=', $id)->pluck(StoredTexts::column($place))
            ->map(static fn (mixed $other): string => mb_strtolower((string) $other))
            ->all());
    }
}
