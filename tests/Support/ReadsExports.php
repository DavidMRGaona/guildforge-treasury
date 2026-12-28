<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use DateTimeInterface;
use Filament\Resources\Pages\Page;
use Livewire\Features\SupportTesting\Testable;
use Modules\Treasury\Filament\Support\ExportAction;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;

/**
 * What is downloaded from the panel, as whoever opens it reads it
 */
trait ReadsExports
{
    /**
     * @param  Testable<Page>  $page
     */
    protected function export(Testable $page, string $format): string
    {
        // As the browser does it: filling the form through Filament's helper is lost in a read-only impersonation
        $page->mountAction(ExportAction::NAME)->set('mountedActions.0.data.format', $format)->callMountedAction()->assertHasNoActionErrors();
        $content = data_get($page->__get('effects'), 'download.content');
        $this->assertIsString($content, 'Nothing was downloaded');

        return (string) base64_decode($content, true);
    }

    /**
     * The sheets of a workbook by name, days as text. None of its cells runs anything.
     *
     * @return array<string, list<list<mixed>>>
     */
    protected function workbook(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'treasury-test-');
        file_put_contents($path, $bytes);
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = [];

            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = array_map(function (Cell $cell): mixed {
                    $this->assertNotInstanceOf(FormulaCell::class, $cell);
                    $value = $cell->getValue();

                    return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
                }, array_values($row->getCells()));
            }
        }

        $reader->close();
        unlink($path);

        return $sheets;
    }

    /**
     * What its properties call it
     */
    protected function titleOf(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'treasury-test-');
        file_put_contents($path, $bytes);
        $core = simplexml_load_string((string) file_get_contents('zip://'.$path.'#docProps/core.xml'), namespace_or_prefix: 'http://purl.org/dc/elements/1.1/');
        unlink($path);

        return (string) ($core->title ?? '');
    }

    /**
     * @return list<list<string|null>>
     */
    protected function csvRows(string $bytes): array
    {
        $this->assertStringStartsWith("\u{FEFF}", $bytes);
        $stream = fopen('php://temp', 'w+b') ?: $this->fail();
        fwrite($stream, substr($bytes, 3));
        rewind($stream);
        $rows = [];

        while (is_array($row = fgetcsv($stream, separator: ';', escape: ''))) {
            $rows[] = $row;
        }

        fclose($stream);

        return $rows;
    }
}
