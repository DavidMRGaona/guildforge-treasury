<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DOMDocument;
use Generator;
use Modules\Treasury\Infrastructure\Export\ExportSheet;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

final class XlsxWorkbookTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/treasury-test-'.bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        rmdir($this->root);
    }

    /**
     * What is written has names in it: nothing of it stays behind
     */
    public function test_nothing_is_left_once_it_is_written(): void
    {
        $during = 0;
        $rows = function () use (&$during): Generator {
            $during = count($this->left());
            yield ['Ana Ejemplo'];
        };

        $this->assertStringStartsWith('PK', (new XlsxWorkbook($this->root))->bytes([new ExportSheet('Libro', ['Concepto'], $rows())], 'Libro'));
        $this->assertSame([1, []], [$during, $this->left()]);
    }

    public function test_nothing_is_left_when_it_fails_half_way(): void
    {
        $rows = static function (): Generator {
            yield ['Ana Ejemplo'];
            throw new RuntimeException('Half way');
        };

        try {
            (new XlsxWorkbook($this->root))->bytes([new ExportSheet('Libro', ['Concepto'], $rows())], 'Libro');
            $this->fail('It was written');
        } catch (RuntimeException $exception) {
            $this->assertSame('Half way', $exception->getMessage());
        }

        $this->assertSame([], $this->left());
    }

    public function test_what_one_cut_short_left_goes_with_the_next(): void
    {
        $elsewhere = $this->root.'/elsewhere';
        mkdir($elsewhere);
        touch($elsewhere.'/kept');
        foreach (['old' => 7_200, 'new' => 60] as $name => $seconds) {
            mkdir($this->root.'/treasury-export-'.$name);
            touch($this->root.'/treasury-export-'.$name.'/part');
            touch($this->root.'/treasury-export-'.$name, time() - $seconds);
        }
        touch($elsewhere, time() - 7_200);
        symlink($elsewhere, $this->root.'/treasury-export-link');

        (new XlsxWorkbook($this->root))->bytes([new ExportSheet('Libro', ['Concepto'], [['Uno']])], 'Libro');

        $this->assertSame(['elsewhere', 'treasury-export-link', 'treasury-export-new'], $this->left());
        $this->assertFileExists($elsewhere.'/kept');

        unlink($this->root.'/treasury-export-link');
        unlink($elsewhere.'/kept');
        unlink($this->root.'/treasury-export-new/part');
        rmdir($elsewhere);
        rmdir($this->root.'/treasury-export-new');
    }

    /**
     * Whoever opens it, or an office that receives it, reads which document it is and nobody's name
     */
    public function test_its_properties_say_which_document_it_is_and_nothing_else(): void
    {
        $parts = $this->parts((new XlsxWorkbook($this->root))->bytes([new ExportSheet('Libro', ['Concepto'], [['Uno']])], 'Cuentas anuales de 2026'));

        foreach ($parts as $name => $part) {
            $this->assertDoesNotMatchRegularExpression('/openspout|untitled/i', $part, $name);
        }
        $core = $this->read($parts['docProps/core.xml']);
        $this->assertSame(['Cuentas anuales de 2026', '', ''], [$this->property($core, 'title'), $this->property($core, 'creator'), $this->property($core, 'lastModifiedBy')]);
        $this->assertSame('', $this->property($this->read($parts['docProps/app.xml']), 'Application'));
    }

    public function test_a_title_somebody_wrote_never_breaks_it(): void
    {
        $title = "Presupuesto \u{1}Dados & <b>\"tablero\"</b>\u{FFFE}\u{FFFF}\x1F\n'uno'";

        $parts = $this->parts((new XlsxWorkbook($this->root))->bytes([new ExportSheet('Libro', ['Concepto'], [['Uno']])], $title));

        $this->assertSame('Presupuesto Dados & <b>"tablero"</b> \'uno\'', $this->property($this->read($parts['docProps/core.xml']), 'title'));
    }

    /**
     * @return array<string, string> by its name inside
     */
    private function parts(string $bytes): array
    {
        $path = $this->root.'/book.xlsx';
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $parts[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }
        $zip->close();
        unlink($path);

        return $parts;
    }

    private function read(string $xml): DOMDocument
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($xml), 'It cannot be opened');

        return $document;
    }

    private function property(DOMDocument $document, string $name): string
    {
        return (string) $document->getElementsByTagNameNS('*', $name)->item(0)?->textContent;
    }

    /**
     * @return list<string>
     */
    private function left(): array
    {
        return array_values(array_diff(scandir($this->root) ?: [], ['.', '..']));
    }
}
