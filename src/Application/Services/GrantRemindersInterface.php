<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

/**
 * The reminders of the deadline to justify a grant, to whoever manages the treasury
 */
interface GrantRemindersInterface
{
    /** Days before the deadline, the nearer first */
    public const array DAYS = [7, 30];

    /**
     * Sends those due today and not sent yet: one with 30 days or fewer left and one with 7 or fewer,
     * while the grant is granted and not justified. A day the task did not run is made up for the
     * next one, and only with the nearer of both.
     *
     * @return int how many grants could not be reminded of; they are tried again the next time
     */
    public function send(): int;

    /**
     * Nobody has to do it any more: justified, refused, or its deadline is another. Their notices are
     * marked as read once the change is saved, and those sent are forgotten: if it is open again, or
     * goes back to that deadline, it is reminded of again.
     */
    public function settle(string $grantId): void;

    /**
     * The grant is not there any more: neither are its notices, once the change is saved
     */
    public function forget(string $grantId): void;

    /**
     * It is not called as its notices say any more: they go once the change is saved, and what is
     * still to be reminded of is told again, as it is called now
     */
    public function tellAgain(string $grantId): void;
}
