<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Support\SavesCategory;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;

final class CreateTreasuryCategory extends CreateRecord
{
    use HasKnowledgeGuideAction;
    use SavesCategory;

    protected static string $resource = TreasuryCategoryResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $category = $this->saveCategory($data, static fn (CategoryDataDTO $category): Category => app(CategoryServiceInterface::class)->create($category));

        return TreasuryCategoryModel::query()->findOrFail($category->id);
    }

    /**
     * To the list: categories are usually added one after another
     */
    protected function getRedirectUrl(): string
    {
        return TreasuryCategoryResource::getUrl();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')]);
    }
}
