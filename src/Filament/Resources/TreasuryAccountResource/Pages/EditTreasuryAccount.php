<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Support\SavesAccount;

final class EditTreasuryAccount extends EditRecord
{
    use SavesAccount;

    protected static string $resource = TreasuryAccountResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [TreasuryAccountResource::deleteAction()];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->saveAccount($data, static fn (AccountDataDTO $account): Account => app(AccountServiceInterface::class)->update((string) $record->getKey(), $account));

        return $record->refresh();
    }
}
