<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\EntryForm;
use Modules\Treasury\Filament\Support\SavesEntry;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

final class EditTreasuryEntry extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesEntry;
    use TellsWhenGone;

    protected static string $resource = TreasuryEntryResource::class;

    /** The entry the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless(TreasuryEntryResource::canEdit($this->getRecord()), 403);
    }

    /**
     * Asked again when saving, about the person alone: when the year was closed meanwhile the
     * service refuses it and says so, rather than an error page
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('create', TreasuryEntryModel::class), 403);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [EntryActions::vouchers(), ChangeHistory::entry(), EntryActions::delete(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.ledger')])];
    }

    /**
     * With the entry as the service reads it, so what is shown is what is compared when saving
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $entry = app(EntryRepositoryInterface::class)->find((string) $this->getRecord()->getKey());
        abort_unless($entry instanceof Entry, 404);
        $this->read = $entry->fingerprint();

        return EntryForm::fill($entry);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->saveEntry(fn (?string $actorId): Entry => app(EntryServiceInterface::class)->update(
            (string) $record->getKey(),
            EntryForm::read($data, $record instanceof TreasuryEntryModel ? $record : null),
            $this->read,
            $actorId,
        ), $data, $record instanceof TreasuryEntryModel ? [$record->account_id, $record->to_account_id, $record->category_id] : []);

        return $record->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return TreasuryEntryResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function goneText(): string
    {
        return 'entries.gone';
    }
}
