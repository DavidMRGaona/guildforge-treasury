<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Exceptions\PendingNotFoundException;
use Modules\Treasury\Domain\Exceptions\PendingRefusedException;

/**
 * What the pages that add and edit something pending share: the service saves it, and what it
 * refuses is said beside the field to change
 */
trait SavesPending
{
    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(PendingDataDTO, ?string): PendingItem  $save  given who saves it
     */
    protected function savePending(array $data, Closure $save): PendingItem
    {
        try {
            return $save(PendingForm::read($data), EntryActions::actor());
        } catch (PendingRefusedException $refused) {
            $message = PendingActions::refusal($refused->reason);
            $field = PendingActions::fieldOf($refused->reason);

            if ($field !== null) {
                throw ValidationException::withMessages(['data.'.$field => $message]);
            }

            EntryActions::tell($message);

            throw new Halt($refused->getMessage(), $refused->getCode(), $refused);
        } catch (PendingNotFoundException $gone) {
            // Deleted while this change waited for its turn
            EntryActions::tell(TreasuryTexts::text('pendings.gone'));

            throw new Halt($gone->getMessage(), $gone->getCode(), $gone);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            throw ValidationException::withMessages(['data.concept' => TreasuryTexts::text('validation.not_saved')]);
        }
    }
}
