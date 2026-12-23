<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Model;

/**
 * What is not offered any more because of what somebody did is still not hidden while its dialog is
 * open: Filament would close it without a word, and the service says why instead
 */
final class OpenDialog
{
    public static function isOf(object $livewire, string $name, Model $record): bool
    {
        $mounted = $livewire instanceof Page ? $livewire->mountedActions[0] ?? null : null;

        return is_array($mounted) && ($mounted['name'] ?? null) === $name && ($mounted['context']['recordKey'] ?? $record->getKey()) === $record->getKey();
    }
}
