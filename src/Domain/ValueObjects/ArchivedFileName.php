<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use App\Domain\PrivateFiles\PrivateFileKind;

/**
 * The name of a voucher inside the ZIP of a grant: its place first, so no two are the same and they
 * stay in the order of the sheet, and then what the file is called when it is opened alone. What it is
 * made of was written by people, and it has to be a name in any system.
 */
final readonly class ArchivedFileName
{
    /** Without its extension. Some systems count the folders too */
    public const int MAX_LENGTH = 100;

    /** A disk allows 255 bytes, the extension included */
    private const int MAX_BYTES = 240;

    private const int DIGITS = 3;

    private function __construct(public string $value) {}

    /**
     * @param  int  $place  from 1
     * @param  int  $of  how many there are
     * @param  string  $day  Y-m-d
     */
    public static function of(int $place, int $of, string $day, string $concept, ?string $documentNumber, PrivateFileKind $kind): self
    {
        $start = str_pad((string) $place, max(self::DIGITS, strlen((string) $of)), '0', STR_PAD_LEFT).' '.$day;
        $number = self::clean((string) $documentNumber);
        $end = $number === '' ? '' : ' '.$number;

        // The number of the document is what it is looked for by: the concept gives way
        $concept = mb_substr(self::clean($concept), 0, max(0, self::MAX_LENGTH - mb_strlen($start.$end) - 1));
        $concept = trim(mb_strcut($concept, 0, max(0, self::MAX_BYTES - strlen($start.$end) - 1), 'UTF-8'));

        $name = mb_strcut($start.($concept === '' ? '' : ' '.$concept).$end, 0, self::MAX_BYTES, 'UTF-8');

        return new self(rtrim($name, ' .').'.'.$kind->extension());
    }

    /**
     * Without control, format or direction characters, nor those a system refuses in a name
     */
    private static function clean(string $text): string
    {
        $text = (string) preg_replace('/[\p{C}]+/u', ' ', mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace('#["/\\\\:*?<>|]+#u', '-', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text), " -\t");

        return trim($text, '. ') === '' ? '' : $text;
    }
}
