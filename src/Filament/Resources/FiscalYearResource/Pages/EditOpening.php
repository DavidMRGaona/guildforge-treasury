<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Support\OpeningForm;
use Modules\Treasury\Filament\Support\SavesOpening;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * «Corregir la apertura» of the first fiscal year, while it is open (TreasuryFiscalYearPolicy;
 * the service checks it again)
 */
final class EditOpening extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesOpening;

    protected static string $resource = FiscalYearResource::class;

    /** The opening the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless(FiscalYearResource::canEdit($this->getRecord()), 403);
    }

    /**
     * Asked again when saving, about the person alone: when the year was closed meanwhile the
     * service refuses it and says so, rather than an error page
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('create', TreasuryFiscalYearModel::class), 403);
    }

    public function getTitle(): string
    {
        $year = $this->getRecord();

        return TreasuryTexts::text('opening.title', ['label' => $year instanceof TreasuryFiscalYearModel ? $year->label : '']);
    }

    public function getBreadcrumb(): string
    {
        return TreasuryTexts::text('opening.edit');
    }

    /**
     * What it opened with, never the columns of the year
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $opening = app(OpeningServiceInterface::class)->current() ?? new Opening([], [], []);
        $this->read = $opening->fingerprint();

        return OpeningForm::fill($opening);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->saveOpening($data, function (Opening $opening, ?string $actorId): void {
            app(OpeningServiceInterface::class)->change($opening, $this->read, $actorId);
        });

        return $record->refresh();
    }

    protected function getSavedNotificationTitle(): string
    {
        return TreasuryTexts::text('opening.saved');
    }

    protected function getRedirectUrl(): string
    {
        return FiscalYearResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')]);
    }
}
