<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\EntryForm;
use Modules\Treasury\Filament\Support\SavesEntry;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Filament\Support\VoucherFields;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

final class CreateTreasuryEntry extends CreateRecord
{
    use SavesEntry;

    protected static string $resource = TreasuryEntryResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('entries.create');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $entry = $this->saveEntry(static fn (?string $actorId): Entry => app(EntryServiceInterface::class)->create(EntryForm::read($data), VoucherFields::read($data), $actorId), $data);

        return TreasuryEntryModel::query()->findOrFail($entry->id);
    }

    /**
     * To the ledger: entries are usually written one after another
     */
    protected function getRedirectUrl(): string
    {
        return TreasuryEntryResource::getUrl();
    }
}
