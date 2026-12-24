<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\AccountRefusedException;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;

/**
 * What the pages that add and edit an account share: the service saves it, and what it refuses is
 * said beside the field to change
 */
trait SavesAccount
{
    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(AccountDataDTO): Account  $save
     */
    protected function saveAccount(array $data, Closure $save): Account
    {
        $type = $data['type'] ?? null;
        $iban = $data['iban'] ?? null;

        try {
            return $save(new AccountDataDTO(
                name: is_string($data['name'] ?? null) ? $data['name'] : '',
                type: (is_string($type) ? AccountType::tryFrom($type) : null) ?? throw new InvalidArgumentException('Unknown type'),
                iban: is_string($iban) ? $iban : null,
                isActive: (bool) ($data['is_active'] ?? true),
            ));
        } catch (AccountRefusedException $refused) {
            if ($refused->reason === AccountRefusal::ChangedMeanwhile) {
                // About the whole page, not about any field
                Notification::make()->danger()->title(TreasuryAccountResource::refusal($refused->reason))->persistent()->send();

                throw new Halt($refused->getMessage(), $refused->getCode(), $refused);
            }

            throw ValidationException::withMessages([
                match ($refused->reason) {
                    AccountRefusal::InSettings, AccountRefusal::HasOpeningBalance, AccountRefusal::HasEntries, AccountRefusal::HasBalanceChecks, AccountRefusal::HasStatements => 'data.is_active',
                    AccountRefusal::OpeningOverdrawn => 'data.type',
                    AccountRefusal::NameTaken => 'data.name',
                } => TreasuryAccountResource::refusal($refused->reason),
            ]);
        } catch (AccountNotFoundException $gone) {
            // Deleted while this change waited for its turn
            Notification::make()->danger()->title(TreasuryTexts::text('accounts.gone'))->persistent()->send();

            throw new Halt($gone->getMessage(), $gone->getCode(), $gone);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            throw ValidationException::withMessages(['data.name' => TreasuryTexts::text('validation.not_saved')]);
        }
    }
}
