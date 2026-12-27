<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use App\Domain\PrivateFiles\PrivateFileKind;
use Modules\Treasury\Domain\ValueObjects\ArchivedFileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a voucher is called inside the ZIP, wherever it is opened
 */
final class ArchivedFileNameTest extends TestCase
{
    #[DataProvider('names')]
    public function test_it_is_told_apart_and_can_be_written_anywhere(string $concept, ?string $number, string $name): void
    {
        $this->assertSame($name, ArchivedFileName::of(7, 40, '2026-03-14', $concept, $number, PrivateFileKind::Pdf)->value);
    }

    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function names(): array
    {
        return [
            'all of it' => ['Compra de dados', 'F-123', '007 2026-03-14 Compra de dados F-123.pdf'],
            'accents stay' => ['Alquiler del salón · niños', null, '007 2026-03-14 Alquiler del salón · niños.pdf'],
            'what systems refuse' => ['Luz: marzo/abril "extra" <1>|?*', 'A\\B', '007 2026-03-14 Luz- marzo-abril -extra- -1 A-B.pdf'],
            'out of its folder' => ['../../etc/passwd', '..', '007 2026-03-14 ..-..-etc-passwd.pdf'],
            'control and direction characters' => ["Compra\n\tde\u{202E}dados\0", null, '007 2026-03-14 Compra de dados.pdf'],
            'nothing left' => ['...', null, '007 2026-03-14.pdf'],
        ];
    }

    public function test_a_long_concept_gives_way_to_the_number_of_the_document(): void
    {
        $name = ArchivedFileName::of(1, 1, '2026-03-14', str_repeat('Compra de dados ', 20), 'F-123', PrivateFileKind::Jpeg)->value;

        $this->assertStringStartsWith('001 2026-03-14 Compra de dados Compra', $name);
        $this->assertStringEndsWith(' F-123.jpg', $name);
        $this->assertLessThanOrEqual(ArchivedFileName::MAX_LENGTH + 4, mb_strlen($name));
    }

    /**
     * What a disk allows is counted in bytes, and an emoji takes four
     */
    public function test_it_fits_in_a_disk_whatever_it_is_written_with(): void
    {
        $name = ArchivedFileName::of(1, 1, '2026-03-14', str_repeat('🎲', 200), str_repeat('🎯', 60), PrivateFileKind::Webp)->value;

        $this->assertLessThanOrEqual(255, strlen($name));
        $this->assertTrue(mb_check_encoding($name, 'UTF-8'));
        $this->assertStringEndsWith('.webp', $name);
    }

    public function test_past_a_thousand_they_still_sort_in_order(): void
    {
        $names = array_map(static fn (int $place): string => ArchivedFileName::of($place, 1_200, '2026-03-14', 'Dados', null, PrivateFileKind::Pdf)->value, [2, 999, 1_000]);
        $sorted = $names;
        sort($sorted);

        $this->assertSame($names, $sorted);
    }
}
