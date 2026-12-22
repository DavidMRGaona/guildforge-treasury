<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use Closure;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

/**
 * Somebody else writes while a change waits for the lock: what they did is there by the time the
 * lock is granted, after anything checked before asking for it. Done once.
 */
final class MeanwhileWriteLock extends TreasuryWriteLock
{
    /**
     * @param  Closure(): void  $meanwhile
     */
    public function __construct(private ?Closure $meanwhile) {}

    public function acquire(): void
    {
        $this->letTheOtherWrite();
        parent::acquire();
    }

    public function share(): void
    {
        $this->letTheOtherWrite();
        parent::share();
    }

    private function letTheOtherWrite(): void
    {
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;

        if ($meanwhile instanceof Closure) {
            $meanwhile();
        }
    }
}
