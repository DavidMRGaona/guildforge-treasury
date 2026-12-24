<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;

/**
 * What the pages that add and edit an activity share: the service saves it, and what it refuses is
 * said beside the field to change
 */
trait SavesActivity
{
    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(ActivityDataDTO, ?string): Activity  $save  given who saves it
     */
    protected function saveActivity(array $data, Closure $save): Activity
    {
        try {
            return $save(ActivityForm::read($data), EntryActions::actor());
        } catch (ActivityRefusedException $refused) {
            $message = ActivityActions::refusal($refused->reason);
            $field = match ($refused->reason) {
                ActivityRefusal::NameTaken => 'name',
                ActivityRefusal::LinkUnavailable => 'link_id',
                // About the whole page, not about any field
                ActivityRefusal::Archived, ActivityRefusal::HasEntries, ActivityRefusal::HasBudget, ActivityRefusal::HasGrants, ActivityRefusal::HasOpenGrants, ActivityRefusal::HasPendings, ActivityRefusal::ChangedMeanwhile => null,
            };

            if ($field !== null) {
                throw ValidationException::withMessages(['data.'.$field => $message]);
            }

            EntryActions::tell($message);

            throw new Halt($refused->getMessage(), $refused->getCode(), $refused);
        } catch (ActivityNotFoundException $gone) {
            // Deleted while this change waited for its turn
            EntryActions::tell(TreasuryTexts::text('activities.gone'));

            throw new Halt($gone->getMessage(), $gone->getCode(), $gone);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            throw ValidationException::withMessages(['data.name' => TreasuryTexts::text('validation.not_saved')]);
        }
    }
}
