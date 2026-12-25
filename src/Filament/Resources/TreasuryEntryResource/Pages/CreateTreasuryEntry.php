<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\EntryForm;
use Modules\Treasury\Filament\Support\SavesEntry;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Filament\Support\VoucherFields;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

final class CreateTreasuryEntry extends CreateRecord
{
    use HasKnowledgeGuideAction;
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
        $entry = $this->saveEntry(function (?string $actorId) use ($data): Entry {
            // Before any file is sent to the store
            $read = EntryForm::read($data);

            return VoucherFields::storing($this, 'data.'.VoucherFields::NAME, $data, new VoucherList, static fn (VoucherList $vouchers): Entry => app(EntryServiceInterface::class)->create($read, $vouchers, $actorId));
        }, $data);

        return TreasuryEntryModel::query()->findOrFail($entry->id);
    }

    /**
     * To the ledger: entries are usually written one after another
     */
    protected function getRedirectUrl(): string
    {
        return TreasuryEntryResource::getUrl();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.ledger')]);
    }
}
