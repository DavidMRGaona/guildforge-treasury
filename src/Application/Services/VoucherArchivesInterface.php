<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Application\DTOs\VoucherArchiveFileDTO;
use Modules\Treasury\Application\DTOs\VoucherArchiveStandingDTO;
use Modules\Treasury\Domain\Enums\VoucherArchiveRefusal;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\VoucherArchiveRefusedException;

/**
 * The vouchers of a grant together in a ZIP, prepared in the background and kept for a few days, one
 * for each grant. It is a copy of what the ledger says, with data of people: it lasts only while it is
 * still what would be prepared now. Who may ask for it is decided before.
 */
interface VoucherArchivesInterface
{
    /**
     * What its ZIP takes now
     *
     * @throws GrantNotFoundException
     */
    public function vouchersOf(string $grantId): GrantVouchersDTO;

    /**
     * Why none can be prepared with those; null when it can
     */
    public function refusal(GrantVouchersDTO $vouchers): ?VoucherArchiveRefusal;

    /**
     * How the ZIP of that grant is, given what it would take now
     */
    public function standing(GrantVouchersDTO $vouchers): VoucherArchiveStandingDTO;

    /**
     * Prepares it in the background and tells whoever asks once it is there. Nothing when it is being
     * prepared already or there is a good one.
     *
     * @throws GrantNotFoundException
     * @throws VoucherArchiveRefusedException
     */
    public function request(string $grantId, ?string $actorId): void;

    /**
     * To hand it over; null when there is none, its time is up or it is not what the ledger says
     *
     * @throws GrantNotFoundException
     */
    public function open(string $grantId, ?string $actorId): ?VoucherArchiveFileDTO;

    /**
     * Deletes those that are not what the ledger says any more. Never inside the transaction that
     * changes it.
     *
     * @return int how many
     */
    public function withdrawOutdated(): int;

    /**
     * Deletes those whose time is up and whatever was left behind, and gives up those nobody finished
     */
    public function prune(): void;
}
