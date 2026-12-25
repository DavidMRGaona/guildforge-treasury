<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Support\SavesPending;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

final class CreateTreasuryPending extends CreateRecord
{
    use HasKnowledgeGuideAction;
    use SavesPending;

    protected static string $resource = TreasuryPendingResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('pendings.create');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $pending = $this->savePending($data, static fn (PendingDataDTO $pending, ?string $actorId): PendingItem => app(PendingServiceInterface::class)->create(is_string($data['fiscal_year_id'] ?? null) ? $data['fiscal_year_id'] : '', $pending, $actorId));

        return TreasuryPendingModel::query()->findOrFail($pending->id);
    }

    protected function getRedirectUrl(): string
    {
        return TreasuryPendingResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.closing')]);
    }
}
