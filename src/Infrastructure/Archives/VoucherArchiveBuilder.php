<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Archives;

use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use Illuminate\Filesystem\Filesystem;
use Modules\Treasury\Application\DTOs\GrantVoucherDTO;
use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Domain\Archives\VoucherArchiveRules;
use Modules\Treasury\Domain\Exceptions\VoucherFilesUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Writes the ZIP: every file is copied to the disk piece by piece, one after another, so none is ever
 * whole in memory. It is moved into place once closed, and only when no file is missing: whoever looks
 * sees it whole or not at all. What it was prepared with always goes.
 */
final readonly class VoucherArchiveBuilder
{
    private const string ZIP = 'archive.zip';

    private const int CHUNK_BYTES = 65536;

    /** Reads that bring nothing before its end, until it is taken as cut short */
    private const int EMPTY_READS = 100;

    public function __construct(
        private PrivateFileStoreInterface $store,
        private VoucherArchiveFiles $files,
        private XlsxWorkbook $workbook,
    ) {}

    /**
     * @param  string  $name  one of VoucherArchiveFiles
     *
     * @throws VoucherFilesUnreadableException
     * @throws RuntimeException when it cannot be written
     */
    public function build(GrantVouchersDTO $vouchers, string $name): void
    {
        $work = $this->files->newWorkFolder();

        try {
            $lines = $vouchers->withFile();
            $this->fetch($work, $lines);
            $this->pack($work, $lines, $this->workbook->bytes([VouchersSheet::of($vouchers)], VouchersSheet::title($vouchers)));

            if (! @rename($work.'/'.self::ZIP, $this->files->path($name))) {
                throw new RuntimeException('The ZIP could not be moved into place');
            }
        } finally {
            (new Filesystem)->deleteDirectory($work);
        }
    }

    /**
     * All of them, though one fails: whoever has to mend them learns of every one at once
     *
     * @param  list<GrantVoucherDTO>  $lines
     */
    private function fetch(string $work, array $lines): void
    {
        $unreadable = [];
        $inARow = 0;

        foreach ($lines as $index => $line) {
            if ($line->file() instanceof VoucherFile && $this->copy($line->file(), $work.'/'.$index)) {
                $inARow = 0;

                continue;
            }

            if ($line->voucher instanceof Voucher) {
                $unreadable[] = (string) $line->voucher->id;
            }

            // Each may take a minute to fail
            if (++$inARow === VoucherArchiveRules::STORE_IS_DOWN_AFTER) {
                break;
            }
        }

        if ($unreadable !== []) {
            throw new VoucherFilesUnreadableException($unreadable, $inARow === VoucherArchiveRules::STORE_IS_DOWN_AFTER);
        }
    }

    /**
     * Whether it came whole, as long as it was when it was stored
     */
    private function copy(VoucherFile $file, string $path): bool
    {
        try {
            $body = $this->store->open($file->path);
        } catch (Throwable) {
            // The store has already told why in the log
            return false;
        }

        $copy = fopen($path, 'xb');

        if ($copy === false) {
            throw new RuntimeException('A file of a voucher could not be written');
        }

        try {
            $copied = 0;

            while (($piece = $this->read($body)) !== '') {
                if ($piece === null) {
                    return false;
                }

                // A full disk writes less than asked
                if (fwrite($copy, $piece) !== strlen($piece)) {
                    throw new RuntimeException('A file of a voucher could not be written');
                }
                $copied += strlen($piece);
            }

            return $copied === $file->bytes;
        } finally {
            fclose($copy);
            $body->close();
        }
    }

    /**
     * @return string|null what comes next, blank at its end; null when it was cut short
     */
    private function read(StreamInterface $body): ?string
    {
        try {
            for ($tries = 0; $tries < self::EMPTY_READS; $tries++) {
                $piece = $body->read(self::CHUNK_BYTES);

                if ($piece !== '' || $body->eof()) {
                    return $piece;
                }

                // It does not fail when the other side stops answering: it reads nothing, for ever
                if ($body->getMetadata('timed_out') === true) {
                    break;
                }
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<GrantVoucherDTO>  $lines
     */
    private function pack(string $work, array $lines, string $sheet): void
    {
        $zip = new ZipArchive;
        $path = $work.'/'.self::ZIP;
        $sheetName = __('treasury::messages.grants.vouchers.sheet_file').'.xlsx';

        $isPacked = $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true
            && $zip->addFromString($sheetName, $sheet, ZipArchive::FL_ENC_UTF_8);

        foreach ($lines as $index => $line) {
            // PDFs and photos are compressed already
            $isPacked = $isPacked
                && $zip->addFile($work.'/'.$index, (string) $line->name, flags: ZipArchive::FL_ENC_UTF_8)
                && $zip->setCompressionName((string) $line->name, ZipArchive::CM_STORE);
        }

        // The files are read here, one by one
        if (! $isPacked || ! @$zip->close() || ! chmod($path, 0600)) {
            throw new RuntimeException('The ZIP could not be written');
        }
    }
}
