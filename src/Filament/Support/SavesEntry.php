<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;

/**
 * What the pages that add and edit an entry share: the service saves it, what it refuses is said
 * beside the field to change, and what it leaves below zero is told once it is saved
 */
trait SavesEntry
{
    /**
     * @param  Closure(?string): Entry  $save  given who saves it
     * @param  array<string, mixed>  $data  what the form held
     * @param  list<string|null>  $before  the accounts and the category it had
     */
    protected function saveEntry(Closure $save, array $data, array $before = []): Entry
    {
        try {
            $entry = $save(EntryActions::actor());
        } catch (EntryRefusedException $refused) {
            $message = EntryActions::refusal($refused->reason);
            $field = EntryActions::fieldOf($refused->reason);

            if ($field === null || $refused->reason === EntryRefusal::ChangedMeanwhile) {
                // About the whole page, not about any field
                EntryActions::tell($message);

                throw new Halt($refused->getMessage(), $refused->getCode(), $refused);
            }

            throw ValidationException::withMessages(['data.'.$field => $message]);
        } catch (EntryNotFoundException $gone) {
            // Deleted while this change waited for its turn
            EntryActions::tell(TreasuryTexts::text('entries.gone'));

            throw new Halt($gone->getMessage(), $gone->getCode(), $gone);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            throw ValidationException::withMessages(['data.concept' => TreasuryTexts::text('validation.not_saved')]);
        }

        Shortfalls::warnAbout($entry, $before);
        SettleFields::warnAbout($entry, $data);

        return $entry;
    }
}
