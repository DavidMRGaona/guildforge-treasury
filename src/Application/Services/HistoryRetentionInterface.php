<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

/**
 * How long the history says who changed what. The core's period for the records of what is done in the
 * panel decides it, and the association chooses it in «Privacidad».
 */
interface HistoryRetentionInterface
{
    /**
     * What is older than that period goes, but nothing from the last approval of annual accounts on:
     * the next assembly may still ask about it. Nothing goes while the period is off or cannot be read.
     *
     * @return int how many changes
     */
    public function forgetOld(): int;
}
