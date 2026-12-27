<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\GrantActions;
use Modules\Treasury\Filament\Support\GrantForm;
use Modules\Treasury\Filament\Support\SavesGrant;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

final class EditTreasuryGrant extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesGrant;
    use TellsWhenGone;

    protected static string $resource = TreasuryGrantResource::class;

    /** The grant the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless(TreasuryGrantResource::canEdit($this->getRecord()), 403);
    }

    /**
     * Asked again when saving, about the person alone: what the grant takes is up to the
     * service, which says it, rather than an error page
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('create', TreasuryGrantModel::class), 403);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [ChangeHistory::grant(), GrantActions::delete(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.grants')])];
    }

    /**
     * With the grant as the service reads it, so what is shown is what is compared when saving
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $grant = app(GrantRepositoryInterface::class)->find((string) $this->getRecord()->getKey());
        abort_unless($grant instanceof Grant, 404);
        $this->read = $grant->fingerprint();

        return GrantForm::fill($grant);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->saveGrant($data, fn (GrantDataDTO $grant, ?string $actorId): Grant => app(GrantServiceInterface::class)->update((string) $record->getKey(), $grant, $this->read, $actorId));

        return $record->refresh();
    }

    protected function saveClosing(): void
    {
        $this->save();
    }

    protected function getRedirectUrl(): string
    {
        return TreasuryGrantResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function goneText(): string
    {
        return 'grants.gone';
    }
}
