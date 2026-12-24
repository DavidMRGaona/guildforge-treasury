<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Domain\Exceptions\PaymentNotFoundException;
use Modules\Treasury\Domain\Exceptions\PaymentRefusedException;

/**
 * What keeps the ledger saying what the payments of other modules say (core, docs/modules/payment-sources.md).
 * These entries are written here alone: EntryServiceInterface is for those written by hand.
 *
 * - One payment, one entry in force, whatever is announced, how many times and in which order.
 * - Its source is asked every time. Only an announced withdrawal, once the source has it no more,
 *   annuls it: a source that is missing or fails changes nothing, and one that has it no more
 *   without having said so leaves it marked for somebody to look at.
 * - In a year open, or closed waiting for approval, its entry changes. In an approved one it stays:
 *   what changed is a reversal and another entry on the first day of the oldest open year.
 */
interface PaymentFollowerInterface
{
    /**
     * Asks the source of a payment how it is now and leaves the ledger saying it. It does nothing
     * for a source nobody asked to follow.
     *
     * @return bool whether its source could be read: what is written down of it waits otherwise
     */
    public function settle(string $sourceType, string $sourceId): bool;

    /**
     * «Conservar» one its source lost: the money was received
     *
     * @throws PaymentNotFoundException
     * @throws PaymentRefusedException
     */
    public function keep(string $paymentId, ?string $actorId): void;

    /**
     * «Anular» one its source lost: there was no such payment. The source is asked again first.
     *
     * @throws PaymentNotFoundException
     * @throws PaymentRefusedException
     */
    public function annul(string $paymentId, ?string $actorId): void;

    /**
     * Deletes the vouchers that wait with a payment, files included. The payment goes on as it was,
     * and comes back to the ledger, if it does, without them.
     *
     * @param  string  $read  the fingerprint of those somebody saw
     *
     * @throws PaymentNotFoundException
     * @throws PaymentRefusedException when they are not the ones that wait now
     */
    public function dropVouchers(string $paymentId, string $read, ?string $actorId): void;

    /**
     * Takes the entries that follow a payment out of a year about to be deleted: they wait for
     * another. Inside the transaction of whoever deletes it, which holds the treasury for itself.
     */
    public function takeOutOf(string $fiscalYearId, ?string $actorId): void;
}
