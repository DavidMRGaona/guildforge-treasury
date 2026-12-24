<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use Generator;
use Modules\Treasury\Infrastructure\Export\ExportSheet;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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

        $this->assertStringStartsWith('PK', (new XlsxWorkbook($this->root))->bytes([new ExportSheet('Libro', ['Concepto'], $rows())]));
        $this->assertSame([1, []], [$during, $this->left()]);
    }

    public function test_nothing_is_left_when_it_fails_half_way(): void
    {
        $rows = static function (): Generator {
            yield ['Ana Ejemplo'];
            throw new RuntimeException('Half way');
        };

        try {
            (new XlsxWorkbook($this->root))->bytes([new ExportSheet('Libro', ['Concepto'], $rows())]);
            $this->fail('It was written');
        } catch (RuntimeException $exception) {
            $this->assertSame('Half way', $exception->getMessage());
        }

        $this->assertSame([], $this->left());
    }

    /**
     * @return list<string>
     */
    private function left(): array
    {
        return array_values(array_diff(scandir($this->root) ?: [], ['.', '..']));
    }
}
