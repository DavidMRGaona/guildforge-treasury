<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Names;

use Modules\Treasury\Domain\Enums\TextPlace;

/**
 * Where each place is in the database, and which texts of a stored list may name somebody: the rest
 * are figures, dates, ids and stored values, which nobody looks for nor changes.
 */
final class StoredTexts
{
    /** What the copy of a closed year calls things */
    public const array NAMES_OF_FIGURES = ['name', 'granter', 'reference', 'activity', 'minutes'];

    /** The fields of the history that hold what somebody wrote, or the name of something */
    public const array FIELDS_OF_HISTORY = [
        'account', 'to_account', 'category', 'activity', 'grant', 'settles_pending', 'opening_pendings',
        'equity_name', 'pending_concept', 'activity_name', 'description',
        'concept', 'counterparty', 'notes', 'source_concept', 'reverses_concept', 'reason',
        'voucher_url', 'voucher_document_number', 'voucher_issuer_tax_id',
        'granter', 'reference', 'purpose', 'report', 'check_note',
        'annual_report', 'inventory_reference', 'minutes',
    ];

    public static function table(TextPlace $place): string
    {
        return 'treasury_'.explode('.', $place->value)[0];
    }

    public static function column(TextPlace $place): string
    {
        return explode('.', $place->value)[1];
    }

    /**
     * The texts a stored value holds, with where each one is; the value itself for a plain column
     *
     * @return list<array{text: string, path: list<int|string>}>
     */
    public static function in(TextPlace $place, #[\SensitiveParameter] string $stored): array
    {
        if ($place !== TextPlace::AnnualFigures && $place !== TextPlace::History) {
            return [['text' => $stored, 'path' => []]];
        }

        $decoded = json_decode($stored, true);

        return match (true) {
            ! is_array($decoded) => [],
            $place === TextPlace::History => self::ofHistory($decoded),
            default => self::ofFigures($decoded, []),
        };
    }

    /**
     * @param  array<array-key, mixed>  $changes
     * @return list<array{text: string, path: list<int|string>}>
     */
    private static function ofHistory(array $changes): array
    {
        $texts = [];

        foreach ($changes as $index => $change) {
            if (! is_array($change)) {
                continue;
            }

            $keys = in_array($change['field'] ?? null, self::FIELDS_OF_HISTORY, true) ? ['name', 'from', 'to'] : ['name'];

            foreach ($keys as $key) {
                if (is_string($change[$key] ?? null)) {
                    $texts[] = ['text' => $change[$key], 'path' => [$index, $key]];
                }
            }
        }

        return $texts;
    }

    /**
     * @param  array<array-key, mixed>  $figures
     * @param  list<int|string>  $path
     * @return list<array{text: string, path: list<int|string>}>
     */
    private static function ofFigures(array $figures, array $path): array
    {
        $texts = [];

        foreach ($figures as $key => $value) {
            $here = [...$path, $key];

            if (is_array($value)) {
                array_push($texts, ...self::ofFigures($value, $here));
            } elseif (is_string($value) && in_array($key, self::NAMES_OF_FIGURES, true)) {
                $texts[] = ['text' => $value, 'path' => $here];
            }
        }

        return $texts;
    }
}
