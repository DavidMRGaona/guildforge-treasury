<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Support\SavesActivity;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;

final class CreateTreasuryActivity extends CreateRecord
{
    use HasKnowledgeGuideAction;
    use SavesActivity;

    protected static string $resource = TreasuryActivityResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('activities.create');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $activity = $this->saveActivity($data, static fn (ActivityDataDTO $activity, ?string $actorId): Activity => app(ActivityServiceInterface::class)->create($activity, $actorId));

        return TreasuryActivityModel::query()->findOrFail($activity->id);
    }

    protected function getRedirectUrl(): string
    {
        return TreasuryActivityResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.budgets')]);
    }
}
