<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Support\SavesAccount;
use Modules\Treasury\Filament\Support\TellsWhenGone;

final class EditTreasuryAccount extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesAccount;
    use TellsWhenGone;

    protected static string $resource = TreasuryAccountResource::class;

    /** The account the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [TreasuryAccountResource::deleteAction(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')])];
    }

    /**
     * With the account as the service reads it, so what is shown is what is compared when saving
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $account = app(AccountRepositoryInterface::class)->find((string) $this->getRecord()->getKey());
        abort_unless($account instanceof Account, 404);
        $this->read = $account->fingerprint();

        return [
            'name' => $account->name->value,
            'type' => $account->type->value,
            'iban' => $account->iban?->value,
            'is_active' => $account->isActive,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $saved = $this->saveAccount($data, fn (AccountDataDTO $account): Account => app(AccountServiceInterface::class)->update((string) $record->getKey(), $account, $this->read));
        // The page stays open: the next change is made on this one
        $this->read = $saved->fingerprint();

        return $record->refresh();
    }

    protected function goneText(): string
    {
        return 'accounts.gone';
    }
}
