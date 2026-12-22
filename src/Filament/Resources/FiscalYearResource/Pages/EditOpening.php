<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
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
    use SavesOpening;

    protected static string $resource = FiscalYearResource::class;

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
        return OpeningForm::fill(app(OpeningServiceInterface::class)->current() ?? new Opening([], [], []));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->saveOpening($data, static function (Opening $opening, ?string $actorId): void {
            app(OpeningServiceInterface::class)->change($opening, $actorId);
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
}
