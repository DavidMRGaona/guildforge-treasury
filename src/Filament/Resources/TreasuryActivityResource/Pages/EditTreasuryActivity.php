<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Support\ActivityActions;
use Modules\Treasury\Filament\Support\ActivityForm;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\SavesActivity;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;

final class EditTreasuryActivity extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesActivity;
    use TellsWhenGone;

    protected static string $resource = TreasuryActivityResource::class;

    /** The activity the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    /** The link it had then, which its fields keep though somebody changes it meanwhile */
    #[Locked]
    public ?string $linkRead = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless(TreasuryActivityResource::canEdit($this->getRecord()), 403);
    }

    /**
     * Asked again when saving, about the person alone: when it was archived meanwhile the service
     * refuses it and says so, rather than an error page
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('create', TreasuryActivityModel::class), 403);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [ChangeHistory::activity(), ActivityActions::delete(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.budgets')])];
    }

    /**
     * With the activity as the service reads it, so what is shown is what is compared when saving
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $activity = app(ActivityRepositoryInterface::class)->find((string) $this->getRecord()->getKey());
        abort_unless($activity instanceof Activity, 404);
        $this->read = $activity->fingerprint();
        $this->linkRead = $activity->link?->toText();

        return ActivityForm::fill($activity);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->saveActivity($data, fn (ActivityDataDTO $activity, ?string $actorId): Activity => app(ActivityServiceInterface::class)->update((string) $record->getKey(), $activity, $this->read, $actorId));

        return $record->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return TreasuryActivityResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function goneText(): string
    {
        return 'activities.gone';
    }
}
