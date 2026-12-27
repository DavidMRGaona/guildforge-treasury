<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\VoucherList;

final readonly class VoucherService implements VoucherServiceInterface
{
    public function __construct(
        private EntryRepositoryInterface $entries,
        private VoucherRepositoryInterface $vouchers,
        private ChangeLogInterface $changes,
    ) {}

    public function of(string $entryId): VoucherList
    {
        return $this->vouchers->of($entryId);
    }

    public function save(string $entryId, VoucherList $vouchers, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($entryId, $vouchers, $read, $actorId): void {
            // The entry alone: no rule of theirs looks at the fiscal years
            $this->entries->lock($entryId) ?? throw EntryNotFoundException::withId($entryId);
            if ($this->entries->isForgotten($entryId)) {
                throw EntryRefusedException::because(EntryRefusal::Forgotten);
            }

            $before = $this->vouchers->of($entryId);

            if (! hash_equals($before->fingerprint(), $read)) {
                throw EntryRefusedException::because(EntryRefusal::ChangedMeanwhile);
            }

            $this->vouchers->replace($entryId, $vouchers);
            $changes = $before->changesTo($this->vouchers->of($entryId));

            // Saved as they were: nothing to tell
            if ($changes !== []) {
                $this->changes->add(ChangeSubject::Entry, $entryId, ChangeAction::VouchersUpdated, $changes, $actorId);
            }
        });
    }
}
