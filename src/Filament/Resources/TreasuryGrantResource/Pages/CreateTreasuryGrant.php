<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\SavesGrant;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

final class CreateTreasuryGrant extends CreateRecord
{
    use HasKnowledgeGuideAction;
    use SavesGrant;

    protected static string $resource = TreasuryGrantResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('grants.create');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $grant = $this->saveGrant($data, static fn (GrantDataDTO $grant, ?string $actorId): Grant => app(GrantServiceInterface::class)->create($grant, $actorId));

        return TreasuryGrantModel::query()->findOrFail($grant->id);
    }

    protected function saveClosing(): void
    {
        $this->create();
    }

    protected function getRedirectUrl(): string
    {
        return TreasuryGrantResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.grants')]);
    }
}
