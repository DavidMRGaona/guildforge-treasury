<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * For the sheets to print, which have no panel around them
 */
trait TellsImpersonation
{
    /**
     * Said on screen, never on paper, as the panel's band would; null when nobody is impersonated
     */
    private function impersonationNotice(): ?string
    {
        $impersonation = app(ImpersonationContextInterface::class);
        $mode = $impersonation->mode();

        if (! $impersonation->isActive() || ! $mode instanceof ImpersonationMode) {
            return null;
        }

        $target = $impersonation->target();

        return TreasuryTexts::text('print.impersonating', [
            'name' => TreasuryTexts::person($target instanceof UserModel ? $target : null),
            'mode' => TreasuryTexts::text('print.impersonation_modes.'.$mode->value),
        ]);
    }
}
