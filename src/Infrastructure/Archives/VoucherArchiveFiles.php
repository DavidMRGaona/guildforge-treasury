<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Archives;

use DateTimeInterface;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Where the ZIPs wait to be downloaded: a private folder with no address, out of the disks the site
 * serves, with random names that say nothing of the grant. Only this class turns a stored name into a
 * path. The migration that drops the table deletes the folder too: it is written there again.
 */
final readonly class VoucherArchiveFiles
{
    private const string FOLDER = 'app/treasury-voucher-archives';

    /** The folders where one is being prepared start like this */
    private const string WORK_PREFIX = '.work-';

    private const string NAME_PATTERN = '/^[A-Za-z0-9]{40}\.zip$/D';

    public function newName(): string
    {
        return Str::random(40).'.zip';
    }

    /**
     * A new folder to prepare one, next to where it will be, that only its owner may enter
     *
     * @throws RuntimeException when it cannot be made
     */
    public function newWorkFolder(): string
    {
        (new Filesystem)->ensureDirectoryExists($this->root(), 0700);
        $work = $this->root().'/'.self::WORK_PREFIX.Str::random(24);

        return @mkdir($work, 0700) ? $work : throw new RuntimeException('No folder to prepare the ZIP');
    }

    public function path(string $name): string
    {
        return $this->isName($name) ? $this->root().'/'.$name : throw new LogicException('Not the name of a ZIP of vouchers');
    }

    public function exists(?string $name): bool
    {
        return $name !== null && $this->isName($name) && is_file($this->path($name));
    }

    /**
     * @return resource|null null when it is not there any more or cannot be read
     */
    public function open(?string $name)
    {
        $stream = $this->exists($name) ? @fopen($this->path((string) $name), 'rb') : false;

        return $stream === false ? null : $stream;
    }

    /**
     * One the disk refuses to delete waits for the next cleaning
     */
    public function delete(?string $name): void
    {
        if ($this->exists($name)) {
            @unlink($this->path((string) $name));
        }
    }

    /**
     * What a process cut short left behind, last touched before that moment. The folder and its files
     * are closed to others again: a server that starts may open the whole storage up.
     *
     * @param  list<string>  $known
     */
    public function clean(array $known, DateTimeInterface $before): void
    {
        if (! is_dir($this->root())) {
            return;
        }

        @chmod($this->root(), 0700);

        foreach (scandir($this->root()) ?: [] as $entry) {
            $path = $this->root().'/'.$entry;
            $isWork = str_starts_with($entry, self::WORK_PREFIX) && is_dir($path);

            if (! $isWork && ! $this->isName($entry)) {
                continue;
            }

            // It may have gone since the listing
            $touched = @filemtime($path);

            if (in_array($entry, $known, true) || $touched === false || $touched >= $before->getTimestamp()) {
                @chmod($path, $isWork ? 0700 : 0600);
            } else {
                $isWork ? (new Filesystem)->deleteDirectory($path) : @unlink($path);
            }
        }
    }

    private function root(): string
    {
        return storage_path(self::FOLDER);
    }

    private function isName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }
}
