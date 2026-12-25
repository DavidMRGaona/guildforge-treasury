<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\PendingActions;
use Modules\Treasury\Filament\Support\PendingForm;
use Modules\Treasury\Filament\Support\SavesPending;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

final class EditTreasuryPending extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesPending;
    use TellsWhenGone;

    protected static string $resource = TreasuryPendingResource::class;

    /** The one the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless(TreasuryPendingResource::canEdit($this->getRecord()), 403);
    }

    /**
     * Asked again when saving, about the person alone: what its year takes is up to the
     * service, which says it, rather than an error page
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('create', TreasuryPendingModel::class), 403);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [ChangeHistory::pending(), PendingActions::delete(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.closing')])];
    }

    /**
     * With it as the service reads it, so what is shown is what is compared when saving
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $pending = app(PendingRepositoryInterface::class)->find((string) $this->getRecord()->getKey());
        abort_unless($pending instanceof PendingItem, 404);
        $this->read = $pending->fingerprint();

        return PendingForm::fill($pending);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->savePending($data, fn (PendingDataDTO $pending, ?string $actorId): PendingItem => app(PendingServiceInterface::class)->update((string) $record->getKey(), $pending, $this->read, $actorId));

        return $record->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return TreasuryPendingResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function goneText(): string
    {
        return 'pendings.gone';
    }
}
