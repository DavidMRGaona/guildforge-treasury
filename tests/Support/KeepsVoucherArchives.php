<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use Illuminate\Filesystem\Filesystem;
use ZipArchive;

/**
 * The ZIPs of vouchers of a test, in a storage folder of its own
 */
trait KeepsVoucherArchives
{
    private string $storageOfTest;

    protected function setUpKeepsVoucherArchives(): void
    {
        $this->storageOfTest = sys_get_temp_dir().'/treasury-archives-'.bin2hex(random_bytes(8));
        (new Filesystem)->makeDirectory($this->storageOfTest.'/app', recursive: true);
        $this->app->useStoragePath($this->storageOfTest);
    }

    protected function tearDownKeepsVoucherArchives(): void
    {
        (new Filesystem)->deleteDirectory($this->storageOfTest);
    }

    protected function archiveFolder(): string
    {
        return $this->storageOfTest.'/app/treasury-voucher-archives';
    }

    /**
     * Everything in the folder, hidden or not
     *
     * @return list<string>
     */
    protected function archiveFiles(): array
    {
        return is_dir($this->archiveFolder()) ? array_values(array_diff(scandir($this->archiveFolder()) ?: [], ['.', '..'])) : [];
    }

    /**
     * What a ZIP has in it, by name and in its order
     *
     * @return array<string, string>
     */
    protected function unpacked(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'treasury-test-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        $files = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $files[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }

        $zip->close();
        unlink($path);

        return $files;
    }
}
