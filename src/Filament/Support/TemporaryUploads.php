<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Files on their way in, which Livewire keeps for a day: those of the treasury may name people, so
 * they go as soon as they are of no use
 */
final class TemporaryUploads
{
    /**
     * The file a field holds: as the browser left it, or as the form gives it
     */
    public static function of(mixed $state): ?TemporaryUploadedFile
    {
        $file = is_array($state) ? array_first($state) : $state;

        return $file instanceof TemporaryUploadedFile ? $file : null;
    }

    /**
     * With what Livewire writes beside it
     */
    public static function forget(TemporaryUploadedFile $file): void
    {
        $file->delete();
        FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($file->getFilename().'.json', false));
    }
}
