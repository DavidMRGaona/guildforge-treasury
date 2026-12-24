<?php

declare(strict_types=1);

namespace Modules\Treasury\Console\Commands;

use Illuminate\Console\Command;
use Modules\Treasury\Application\Services\GrantRemindersInterface;

final class RemindGrantDeadlines extends Command
{
    protected $signature = 'treasury:remind-grants';

    protected $description = 'Remind whoever manages the treasury of the grants to justify soon';

    public function handle(GrantRemindersInterface $reminders): int
    {
        $failed = $reminders->send();

        if ($failed > 0) {
            $this->error(sprintf('Grants that could not be reminded of: %d', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
