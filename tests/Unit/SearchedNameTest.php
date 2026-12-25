<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\Exceptions\UnreadableTextException;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchedNameTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function found(): array
    {
        return [
            'as it is' => ['Ana', 'Préstamo de Ana'],
            'capitals' => ['ana garcía', 'PRÉSTAMO DE ANA GARCÍA'],
            'accents left out of the search' => ['Ana Garcia', 'Préstamo de Ana García'],
            'accents left out of the text' => ['José Núñez', 'Pago a Jose Nunez'],
            'accents written apart' => ['García', "Garci\u{0301}a"],
            'several spaces' => ['Ana García', "Ana  \u{00A0}García"],
            'joined by a hyphen, as in a link' => ['Ana García', 'https://example.org/factura-ana-garcia.pdf'],
            'joined by an escaped space' => ['Ana García', 'https://example.org/Ana%20Garcia'],
            'between signs' => ['Ana', '(Ana), pagado'],
            'a tax number with its signs' => ['12345678Z', 'NIF 12.345.678-Z'],
            'a tax number without them' => ['12.345.678-Z', '12345678Z'],
            'a phone in groups' => ['600123456', 'Llamar al 600 12 34 56'],
            'an address' => ['ana@example.org', 'Escribir a Ana@Example.org.'],
            'an address with many digits' => ['ana_garcia123456@example.org', 'Factura de ana_garcia123456@example.org'],
            'an address of digits' => ['600123456@example.org', 'Escribir a 600123456@example.org'],
            'a number with its country' => ['+34 600 123 456', 'Llamar al +34600123456'],
            'many spaces, as banks write them' => ['Ana García', 'BIZUM DE ANA          GARCIA'],
            'between bars' => ['Ana García', 'DEVOLUCION|ANA|GARCIA|30'],
            'accents escaped in a link' => ['Ana García', 'https://example.org/Ana%20Garc%C3%ADa.pdf'],
            'accents apart and escaped in a link' => ['Ana García', 'https://example.org/ana-garci%CC%81a'],
            'a word that starts with an escaped accent' => ['Ana Álvarez', 'https://example.org/Ana%20%C3%81lvarez'],
            'a word that starts with an escaped accent, after a hyphen' => ['Ana Álvarez', 'https://example.org/ana-%C3%A1lvarez.pdf'],
            'a first word that starts with an escaped accent' => ['Álvaro Íñiguez', 'https://example.org/de%20%C3%81lvaro_%C3%8D%C3%B1iguez'],
            'after an escaped space' => ['Ana García', 'https://example.org/factura%20ana%20garcia'],
            'an address in a link' => ['ana@example.org', 'https://example.org/?de=ana%40example.org'],
            'an address after an escaped space' => ['ana@example.org', 'https://example.org/de%20ana@example.org'],
            'an address between signs' => ['ana@example.org', 'Ana <ana@example.org>, pagado'],
            'an address almost without letters' => ['_@x', 'Escribir a _@x.'],
            'an accent for an apostrophe' => ["Pat O'Brien", "Pat O\u{00B4}Brien"],
            'a grave accent for an apostrophe' => ["Pat O'Brien", 'Pat O`Brien'],
            'with an apostrophe' => ["O'Brien", "Señor O'Brien"],
        ];
    }

    #[DataProvider('found')]
    public function test_it_is_found_however_it_is_written(string $name, string $text): void
    {
        $this->assertTrue(SearchedName::fromString($name)->isIn($text));
    }

    /**
     * The longest text there may be, full of whatever goes between two words or after a letter
     *
     * @return array<string, array{string}>
     */
    public static function full(): array
    {
        return array_map(static fn (string $of): array => [str_repeat($of, intdiv(20_000, mb_strlen($of)))], [
            'escaped spaces' => '%20', 'spaces' => ' ', 'other spaces' => "\u{00A0}", 'both spaces' => ' %20', 'escaped signs' => '%2F', 'signs' => '.',
            'signs and spaces' => '. ', 'percent signs' => '%', 'accents' => "\u{0301}", 'escaped accents' => '%CC%81', 'letters' => 'a', 'the name itself' => 'Ana ', 'a part of the number' => '6 ',
        ]);
    }

    #[DataProvider('full')]
    public function test_a_text_full_of_anything_is_read(string $much): void
    {
        foreach (['Ana García', 'ana@example.org', '600 123 456'] as $name) {
            $searched = SearchedName::fromString($name);

            foreach (['Ana'.$much, 'Ana'.$much.'García', 'ana@example.org'.$much, '600'.$much.'12'] as $text) {
                $this->assertSame($searched->isIn($text), str_contains($searched->replacedIn($text, '[X]'), '[X]'));
            }

            $this->assertTrue($searched->isIn($much.' '.$name));
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function notFound(): array
    {
        return [
            'inside another word' => ['Ana', 'Cena de la semana'],
            'the beginning of another word' => ['Ana', 'Regalo para Anabel'],
            'the beginning, with an accent after it' => ['Jos', 'Pago a José'],
            'only a part' => ['Ana García', 'Pago a Ana Gómez'],
            'the words in another order' => ['Ana García', 'García Ana'],
            'the surname first' => ['Ana García López', 'García López, Ana'],
            'the beginning, with an escaped accent after it' => ['Garc', 'https://example.org/garc%C3%ADa'],
            'after an escaped letter' => ['Ana', 'https://example.org/%C3%B1ana'],
            'too many signs between' => ['Ana García', 'Ana .... García'],
            'the end of a longer address' => ['ana@example.org', 'jose.ana@example.org'],
            'an address of a longer domain' => ['ana@example.org', 'ana@example.org.uk'],
            'an address of another domain' => ['ana@example.org', 'ana@example.org-uk.com'],
            'an address with something else after its name' => ['ana@example.org', 'ana.perez@example.org'],
            'a longer number' => ['12345678', '123456789'],
            'other signs of a pattern' => ['a.c', 'abc'],
        ];
    }

    #[DataProvider('notFound')]
    public function test_it_is_not_found_in_something_else(string $name, string $text): void
    {
        $this->assertFalse(SearchedName::fromString($name)->isIn($text));
    }

    public function test_every_time_it_is_said_is_replaced_and_nothing_else_changes(): void
    {
        $this->assertSame(
            'Préstamo de [X], devuelto a [X] (año 2027)',
            SearchedName::fromString('ana garcia')->replacedIn('Préstamo de Ana García, devuelto a ANA GARCÍA (año 2027)', '[X]'),
        );
        $this->assertSame('Ninguna $1 aquí', SearchedName::fromString('Ana')->replacedIn('Ninguna $1 aquí', '[X]'));
        $this->assertSame('$1 \0', SearchedName::fromString('Ana')->replacedIn('Ana', '$1 \0'));
    }

    public function test_a_long_text_is_shown_around_the_name(): void
    {
        $name = SearchedName::fromString('ana garcia');

        $this->assertSame('…ñó Ana García, y…', $name->excerptOf(str_repeat('ñó', 40).' Ana García, y '.str_repeat('más ', 40), 3));
        $this->assertSame('A Ana García', $name->excerptOf('A Ana García', 20));
        $this->assertSame('Nada', $name->excerptOf('Nada', 2));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tooLittle(): array
    {
        return ['nothing' => [''], 'spaces' => ['   '], 'a letter' => ['A'], 'only signs' => ['--..']];
    }

    #[DataProvider('tooLittle')]
    public function test_it_needs_two_letters_or_digits(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        SearchedName::fromString($name);
    }

    public function test_it_is_at_most_as_long_as_a_name_may_be(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SearchedName::fromString(str_repeat('a', SearchedName::MAX_LENGTH + 1));
    }

    public function test_a_text_it_cannot_read_is_never_taken_for_one_without_the_name(): void
    {
        $this->expectException(UnreadableTextException::class);
        SearchedName::fromString('Ana')->isIn("Ana \xB1");
    }

    public function test_it_hides_when_dumped(): void
    {
        $this->assertStringNotContainsString('García', print_r(SearchedName::fromString('Ana García'), true));
    }
}
