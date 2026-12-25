<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Support\SavesAccount;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;

final class CreateTreasuryAccount extends CreateRecord
{
    use HasKnowledgeGuideAction;
    use SavesAccount;

    protected static string $resource = TreasuryAccountResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $account = $this->saveAccount($data, static fn (AccountDataDTO $account): Account => app(AccountServiceInterface::class)->create($account));

        return TreasuryAccountModel::query()->findOrFail($account->id);
    }

    /**
     * To the list: accounts are usually added one after another
     */
    protected function getRedirectUrl(): string
    {
        return TreasuryAccountResource::getUrl();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')]);
    }
}
