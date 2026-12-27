<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Archives;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Domain\Archives\VoucherArchiveRules;
use Modules\Treasury\Domain\Enums\VoucherArchiveRefusal;
use Modules\Treasury\Domain\Enums\VoucherArchiveStatus;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\VoucherFilesUnreadableException;
use Modules\Treasury\Infrastructure\Export\ExportFailedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherArchiveModel;
use Modules\Treasury\Jobs\BuildVoucherArchiveJob;
use Modules\Treasury\Notifications\VoucherArchiveNotification;
use Throwable;

/**
 * What the job that prepares a ZIP does. Every attempt writes a file of its own and only the one that
 * finds the ZIP still waited for keeps it, so two at once are harmless.
 */
final readonly class VoucherArchivePreparation
{
    public function __construct(
        private VoucherArchivesInterface $archives,
        private VoucherArchiveBuilder $builder,
        private VoucherArchiveFiles $files,
    ) {}

    /**
     * @throws VoucherFilesUnreadableException|ExportFailedException to be tried again; neither says anything of what is in it
     */
    public function prepare(string $archiveId, ?string $actorId): void
    {
        $archive = TreasuryVoucherArchiveModel::query()->find($archiveId);

        if (! $archive instanceof TreasuryVoucherArchiveModel || $archive->status !== VoucherArchiveStatus::Pending) {
            $this->tellIfGivenUp($archiveId, $actorId);

            return;
        }

        $name = $this->files->newName();

        try {
            $vouchers = $this->archives->vouchersOf($archive->grant_id);

            if ($this->archives->refusal($vouchers) instanceof VoucherArchiveRefusal) {
                // They changed since it was asked for, and trying again would not help
                $this->fail($archiveId, $actorId);

                return;
            }

            $this->builder->build($vouchers, $name);
            $isWanted = $this->handOver($archiveId, $name, $vouchers);
        } catch (GrantNotFoundException) {
            // Its row went with it
            $this->files->delete($name);

            return;
        } catch (Throwable $failure) {
            $this->files->delete($name);

            throw $failure instanceof VoucherFilesUnreadableException ? $failure : new ExportFailedException($failure);
        }

        if ($isWanted === true) {
            Log::info('A ZIP of the vouchers of a grant is ready', ['grant_id' => $archive->grant_id, 'archive_id' => $archiveId]);
            $this->tell($archive, $actorId);

            return;
        }

        $this->files->delete($name);

        if ($isWanted === false) {
            BuildVoucherArchiveJob::dispatch($archiveId, $actorId);
        } else {
            $this->tellIfGivenUp($archiveId, $actorId);
        }
    }

    /**
     * There will be none: which files could not be read is kept for whoever asks, by the id of their voucher
     */
    public function fail(string $archiveId, ?string $actorId, ?Throwable $failure = null): void
    {
        $archive = TreasuryVoucherArchiveModel::query()->find($archiveId);
        $isUnreadable = $failure instanceof VoucherFilesUnreadableException;

        // Only while it is waited for: another attempt may have just handed it over
        $isFailed = TreasuryVoucherArchiveModel::query()->whereKey($archiveId)->where('status', VoucherArchiveStatus::Pending->value)->update([
            'status' => VoucherArchiveStatus::Failed->value,
            'unreadable' => $isUnreadable ? json_encode($failure->voucherIds) : null,
            'is_store_down' => $isUnreadable && $failure->isStoreDown,
        ]) > 0;

        if ($isFailed && $archive instanceof TreasuryVoucherArchiveModel) {
            Log::warning('A ZIP of the vouchers of a grant could not be prepared', ['grant_id' => $archive->grant_id, 'archive_id' => $archiveId, 'exception' => $failure instanceof Throwable ? $failure::class : null]);
            $this->tell($archive, $actorId);
        } else {
            $this->tellIfGivenUp($archiveId, $actorId);
        }
    }

    /**
     * The cleaning gives up one that takes too long without knowing who asked for it: only its job does
     */
    private function tellIfGivenUp(string $archiveId, ?string $actorId): void
    {
        $archive = TreasuryVoucherArchiveModel::query()->whereKey($archiveId)->where('status', VoucherArchiveStatus::Failed->value)->first();

        if ($archive instanceof TreasuryVoucherArchiveModel) {
            $this->tell($archive, $actorId);
        }
    }

    /**
     * Only when the ledger still says what is in it. Whoever changes the ledger looks at the ZIPs once
     * the change is committed, waiting for this one: either this reads the change or they delete it.
     *
     * @return bool|null null when nobody waits for it any more, false when it has to be prepared again
     */
    private function handOver(string $archiveId, string $name, GrantVouchersDTO $vouchers): ?bool
    {
        return DB::transaction(function () use ($archiveId, $name, $vouchers): ?bool {
            $archive = TreasuryVoucherArchiveModel::query()->lockForUpdate()->find($archiveId);

            if (! $archive instanceof TreasuryVoucherArchiveModel || $archive->status !== VoucherArchiveStatus::Pending) {
                return null;
            }

            $fingerprint = $vouchers->fingerprint();

            if ($this->archives->vouchersOf($archive->grant_id)->fingerprint() !== $fingerprint) {
                return false;
            }

            return $archive->update([
                'status' => VoucherArchiveStatus::Ready,
                'file' => $name,
                'fingerprint' => $fingerprint,
                'expires_at' => now()->addDays(VoucherArchiveRules::LIFETIME_DAYS),
            ]);
        });
    }

    /**
     * Whoever asked for it. That it cannot be told never costs the ZIP.
     */
    private function tell(TreasuryVoucherArchiveModel $archive, ?string $actorId): void
    {
        if ($actorId === null) {
            return;
        }

        try {
            UserModel::query()->find($actorId)?->notify(new VoucherArchiveNotification($archive->id, $archive->grant_id));
        } catch (Throwable $failure) {
            Log::error('What became of a ZIP of vouchers could not be told', ['user_id' => $actorId, 'exception' => $failure::class]);
        }
    }
}
