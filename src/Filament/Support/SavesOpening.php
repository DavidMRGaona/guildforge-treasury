<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\ValueObjects\Opening;

/**
 * What the page that opens the first fiscal year and the one that corrects its opening share: the
 * service saves it, and what it refuses is said beside its field or on a notice
 */
trait SavesOpening
{
    /**
     * @template T
     *
     * @param  array<string, mixed>  $data
     * @param  Closure(Opening, ?string): T  $save  given the opening and who saves it
     * @return T
     */
    protected function saveOpening(array $data, Closure $save): mixed
    {
        $actor = auth()->id();

        try {
            return $save(OpeningForm::read($data), is_string($actor) ? $actor : null);
        } catch (OpeningRefusedException $refused) {
            $message = TreasuryTexts::text('opening.refusals.'.$refused->reason->value);

            if (in_array($refused->reason, [OpeningRefusal::NameTaken, OpeningRefusal::CategoryInactive], true)) {
                throw ValidationException::withMessages(['data.equity' => $message]);
            }
        } catch (FiscalYearRefusedException $refused) {
            $message = FiscalYearActions::refusal($refused->reason);

            if ($refused->reason === FiscalYearRefusal::StartNotOffered) {
                throw ValidationException::withMessages(['data.starts_on' => $message]);
            }
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            $message = TreasuryTexts::text('validation.not_saved');
        }

        Notification::make()->danger()->title($message)->persistent()->send();

        throw new Halt;
    }
}
