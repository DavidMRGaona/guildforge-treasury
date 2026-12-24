<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;

/**
 * Every night, once the payments are in the ledger: fees that came after their line, and texts
 * nobody needs any more
 */
final class LookOverStatementsJob implements ShouldQueue
{
    use Queueable;

    public function handle(StatementMatchServiceInterface $matches, StatementLineServiceInterface $lines): void
    {
        $matches->matchFees();
        $lines->forgetTexts();
    }
}
