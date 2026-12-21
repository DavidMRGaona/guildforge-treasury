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
     * @throws SettingsRefusedException
     */
    public function save(TreasurySettings $settings): void;
}
