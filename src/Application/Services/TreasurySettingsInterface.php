<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Domain\Exceptions\SettingsRefusedException;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;

/**
 * The treasury settings, read from the table and never from the cache: rules are decided on them
 */
interface TreasurySettingsInterface
{
    public function current(): TreasurySettings;

    /**
     * Whether the month may still be chosen: only while there is no fiscal year
     */
    public function canChangeStartMonth(): bool;

    /**
     * Saves them all, so it is refused when they are not the ones that were read any more
     *
     * @param  TreasurySettings  $read  the settings the change was made on
     *
     * @throws SettingsRefusedException
     */
    public function save(TreasurySettings $settings, TreasurySettings $read): void;
}
