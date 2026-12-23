<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Linking\Contracts\LinkableRecordSourceInterface;
use App\Application\Linking\DTOs\LinkableRecordDTO;
use App\Application\Linking\Services\LinkableRecordLookupInterface;
use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\RecordLink;

/**
 * The records of the site an activity may be linked to, as whoever looks may see them: what they
 * may not, or is not there any more, reads the same.
 */
final class LinkedRecords
{
    /**
     * The types there are now, and the one stored though nobody offers it any more
     *
     * @return array<string, string>
     */
    public static function types(?string $stored = null): array
    {
        $types = self::lookup()->types();

        return $stored === null || isset($types[$stored]) ? $types : [...$types, $stored => self::text('type_unavailable')];
    }

    /**
     * What is offered for a search; the latest ones for a blank one
     *
     * @return array<string, string>
     */
    public static function options(mixed $type, string $search = ''): array
    {
        $options = [];

        if (is_string($type) && $type !== '') {
            foreach (self::lookup()->search($type, $search, EntryActions::actor() ?? LinkableRecordSourceInterface::VISITOR) as $record) {
                $options[$record->id] = self::label($record);
            }
        }

        return $options;
    }

    public static function find(mixed $type, mixed $id): ?LinkableRecordDTO
    {
        try {
            $link = new RecordLink(is_string($type) ? $type : '', is_scalar($id) ? (string) $id : '');
        } catch (InvalidArgumentException) {
            return null;
        }

        return self::lookup()->find($link->type, $link->id, EntryActions::actor() ?? LinkableRecordSourceInterface::VISITOR);
    }

    /**
     * «Jornadas de rol · 05/03/2027»
     */
    public static function label(LinkableRecordDTO $record): string
    {
        $day = match (true) {
            ! $record->date instanceof DateTimeImmutable => null,
            // A calendar day keeps its day; an instant is shown in the display zone
            $record->dateIsDay => $record->date->format('d/m/Y'),
            default => app(TimezoneServiceInterface::class)->format($record->date, 'd/m/Y'),
        };

        return $day === null ? $record->title : $record->title.' · '.$day;
    }

    /**
     * «Evento: Jornadas de rol · 05/03/2027», or that it is not available
     */
    public static function describe(RecordLink $link): string
    {
        $record = self::find($link->type, $link->id);

        return $record instanceof LinkableRecordDTO
            ? (self::lookup()->types()[$link->type] ?? self::text('type_unavailable')).': '.self::label($record)
            : self::text('unavailable');
    }

    public static function text(string $key): string
    {
        return TreasuryTexts::text('activities.link.'.$key);
    }

    private static function lookup(): LinkableRecordLookupInterface
    {
        return app(LinkableRecordLookupInterface::class);
    }
}
