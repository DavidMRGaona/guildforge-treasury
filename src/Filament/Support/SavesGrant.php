<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Exceptions\GrantLeavesMoneyException;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;

/**
 * What the pages that add and edit a grant share: the service saves it, and what it refuses is said
 * beside the field to change
 */
trait SavesGrant
{
    use ConfirmsMoneyLeft;

    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(GrantDataDTO, ?string): Grant  $save  given who saves it
     */
    protected function saveGrant(array $data, Closure $save): Grant
    {
        try {
            return $save(GrantForm::read($data, $this->acceptedLeft), EntryActions::actor());
        } catch (GrantLeavesMoneyException $asked) {
            $this->askAboutMoneyLeft($asked->left);

            throw new Halt($asked->getMessage(), $asked->getCode(), $asked);
        } catch (GrantRefusedException $refused) {
            $message = GrantActions::refusal($refused->reason);
            $field = match ($refused->reason) {
                GrantRefusal::ActivityUnavailable, GrantRefusal::ActivityFixed => 'activity_id',
                GrantRefusal::ActivityArchived, GrantRefusal::HasShares, GrantRefusal::HasPendings, GrantRefusal::HasBefore => 'status',
                GrantRefusal::NotBefore => 'granted_on',
                GrantRefusal::PendingUnavailable => ['opening_pendings', 'opening_to_pay'],
                GrantRefusal::PendingInUse, GrantRefusal::PendingOverLeft => 'opening_to_pay',
                // About the whole page, not about any field
                GrantRefusal::ChangedMeanwhile, GrantRefusal::InAccounts => null,
            };

            if ($field !== null) {
                throw ValidationException::withMessages(array_fill_keys(array_map(static fn (string $name): string => 'data.'.$name, (array) $field), $message));
            }

            EntryActions::tell($message);

            throw new Halt($refused->getMessage(), $refused->getCode(), $refused);
        } catch (GrantNotFoundException $gone) {
            // Deleted while this change waited for its turn
            EntryActions::tell(TreasuryTexts::text('grants.gone'));

            throw new Halt($gone->getMessage(), $gone->getCode(), $gone);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            throw ValidationException::withMessages(['data.granter' => TreasuryTexts::text('validation.not_saved')]);
        }
    }
}
