<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Media;

use App\Application\Media\Contracts\ConcealsUnusedMediaFiles;
use App\Infrastructure\Media\Sources\EloquentColumnMediaSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;

/**
 * The files of the vouchers. The media library is seen by who may not see the treasury, so it only
 * learns that a file is of an entry, never of which: neither its concept, its day nor its amount.
 */
final class VoucherMediaSource extends EloquentColumnMediaSource implements ConcealsUnusedMediaFiles
{
    /** Stored with each usage: never rename it */
    public const string TYPE = 'treasury.vouchers';

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return TreasuryTexts::text('vouchers.media.source');
    }

    public function folders(): array
    {
        return [VoucherFile::FOLDER];
    }

    /**
     * No rich editor writes into the module's folder
     *
     * @return list<string>
     */
    public function excludedSubfolders(): array
    {
        return [];
    }

    protected function modelClass(): string
    {
        return TreasuryVoucherModel::class;
    }

    protected function column(): string
    {
        return 'file_path';
    }

    protected function role(): string
    {
        return TreasuryTexts::text('vouchers.media.role');
    }

    protected function titleOf(Model $record): string
    {
        return TreasuryTexts::text('vouchers.media.title');
    }

    protected function editUrlOf(Model $record, object $user): ?string
    {
        $entry = $record->getRelationValue('entry');

        return match (true) {
            // It waits with its payment, and is seen beside it
            ! $entry instanceof TreasuryEntryModel => Gate::forUser($user)->allows('viewAny', TreasuryEntryModel::class) ? TreasuryEntryResource::getUrl('payments') : null,
            Gate::forUser($user)->allows('view', $entry) => TreasuryEntryResource::getUrl('view', ['record' => $entry]),
            default => null,
        };
    }
}
