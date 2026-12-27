<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

/**
 * The ledger is seen with any treasury permission and written with `treasury.manage`, one entry at
 * a time: there is no bulk deletion. The service checks the state of the fiscal year again on
 * every write.
 */
final class TreasuryEntryPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryEntryModel $entry): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function update(UserModel $user, TreasuryEntryModel $entry): bool
    {
        return $entry->fiscalYear->isOpen() && ($entry->payment_id === null || $entry->reverses_entry_id === null) && $this->create($user);
    }

    /**
     * One that comes from another module follows its source
     */
    public function delete(UserModel $user, TreasuryEntryModel $entry): bool
    {
        return $entry->payment_id === null && $this->update($user, $entry);
    }

    /**
     * «Contraasiento»: for an entry of an approved year, which is neither changed nor deleted
     */
    public function reverse(UserModel $user, TreasuryEntryModel $entry): bool
    {
        return $entry->fiscalYear->isApproved() && $entry->reverses_entry_id === null && $entry->payment_id === null && $this->create($user);
    }

    /**
     * They change no figure, so they are written whatever the state of the year, until they go at the end of
     * their period
     */
    public function changeVouchers(UserModel $user, TreasuryEntryModel $entry): bool
    {
        return $entry->forgotten_at === null && $this->create($user);
    }

    /**
     * The ledger as a file, which is out of here for good
     */
    public function exportAny(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::VIEW_ANY);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryEntryModel $entry): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryEntryModel $entry): bool
    {
        return false;
    }
}
