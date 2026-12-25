<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Support\SavesCategory;
use Modules\Treasury\Filament\Support\TellsWhenGone;

final class EditTreasuryCategory extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesCategory;
    use TellsWhenGone;

    protected static string $resource = TreasuryCategoryResource::class;

    /** The category the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [TreasuryCategoryResource::deleteAction(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')])];
    }

    /**
     * With the category as the service reads it, so what is shown is what is compared when saving
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $category = app(CategoryRepositoryInterface::class)->find((string) $this->getRecord()->getKey());
        abort_unless($category instanceof Category, 404);
        $this->read = $category->fingerprint();

        return [
            'name' => $category->name->value,
            'type' => $category->type->value,
            'model_line' => $category->line?->value,
            'equity_kind' => $category->equityKind?->value,
            'is_prize' => $category->isPrize,
            'is_active' => $category->isActive,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->id();
        $saved = $this->saveCategory($data, fn (CategoryDataDTO $category): Category => app(CategoryServiceInterface::class)->update((string) $record->getKey(), $category, $this->read, is_string($actor) ? $actor : null));
        // The page stays open: the next change is made on this one
        $this->read = $saved->fingerprint();

        return $record->refresh();
    }

    protected function goneText(): string
    {
        return 'categories.gone';
    }
}
