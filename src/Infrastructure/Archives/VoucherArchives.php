<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Archives;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Application\DTOs\VoucherArchiveFileDTO;
use Modules\Treasury\Application\DTOs\VoucherArchiveStandingDTO;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Domain\Archives\VoucherArchiveRules;
use Modules\Treasury\Domain\Enums\VoucherArchiveRefusal;
use Modules\Treasury\Domain\Enums\VoucherArchiveStatus;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\VoucherArchiveRefusedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherArchiveModel;
use Modules\Treasury\Jobs\BuildVoucherArchiveJob;
use Throwable;

/**
 * Whoever changes the row of a ZIP holds it first, and files are deleted once that is committed. The
 * logs say who asked for it and who downloaded it, by id, and never where its file is.
 */
final readonly class VoucherArchives implements VoucherArchivesInterface
{
    public function __construct(
        private GrantVouchers $vouchers,
        private VoucherArchiveFiles $files,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function vouchersOf(string $grantId): GrantVouchersDTO
    {
        return $this->vouchers->of($grantId);
    }

    public function refusal(GrantVouchersDTO $vouchers): ?VoucherArchiveRefusal
    {
        return match (true) {
            $vouchers->withFile() === [] => VoucherArchiveRefusal::Nothing,
            $vouchers->bytes() > VoucherArchiveRules::MAX_BYTES => VoucherArchiveRefusal::TooBig,
            default => null,
        };
    }

    public function standing(GrantVouchersDTO $vouchers): VoucherArchiveStandingDTO
    {
        $archive = $this->of($vouchers->grantId);

        if (! $archive instanceof TreasuryVoucherArchiveModel || ($archive->status === VoucherArchiveStatus::Ready && ! $this->isGood($archive, $vouchers))) {
            return new VoucherArchiveStandingDTO;
        }

        return new VoucherArchiveStandingDTO(
            $archive->status,
            $archive->expires_at?->toDateTimeImmutable(),
            $archive->unreadable ?? [],
            $archive->is_store_down,
        );
    }

    public function request(string $grantId, ?string $actorId): void
    {
        if ($this->impersonation->isActive()) {
            throw VoucherArchiveRefusedException::because(VoucherArchiveRefusal::Impersonating);
        }

        $vouchers = $this->vouchers->of($grantId);
        $refusal = $this->refusal($vouchers);

        if ($refusal instanceof VoucherArchiveRefusal) {
            throw VoucherArchiveRefusedException::because($refusal);
        }

        try {
            $archiveId = $this->start($vouchers);
        } catch (UniqueConstraintViolationException) {
            // Somebody else asked at the same time
            return;
        }

        if ($archiveId === null) {
            return;
        }

        Log::info('A ZIP of the vouchers of a grant was asked for', ['actor_id' => $actorId, 'grant_id' => $grantId, 'archive_id' => $archiveId]);

        try {
            BuildVoucherArchiveJob::dispatch($archiveId, $actorId);
        } catch (Throwable $failure) {
            // A queue that runs the jobs at once gets here too when one fails, which it has already told
            if ($this->giveUp($archiveId)) {
                Log::error('A ZIP of vouchers could not be queued', ['grant_id' => $grantId, 'exception' => $failure::class]);

                throw VoucherArchiveRefusedException::because(VoucherArchiveRefusal::NotQueued);
            }
        }
    }

    public function open(string $grantId, ?string $actorId): ?VoucherArchiveFileDTO
    {
        $vouchers = $this->vouchers->of($grantId);
        $archive = $this->of($grantId);

        if (! $archive instanceof TreasuryVoucherArchiveModel || $archive->status !== VoucherArchiveStatus::Ready || ! $this->isGood($archive, $vouchers)) {
            $this->withdrawOutdated();

            return null;
        }

        $stream = $this->files->open($archive->file);

        if ($stream === null) {
            return null;
        }

        // While impersonating, the account of the request downloads nothing
        $actorId = $this->impersonation->impersonator()?->getAuthIdentifier() ?? $actorId;
        Log::info('The ZIP of the vouchers of a grant was downloaded', ['actor_id' => $actorId, 'grant_id' => $grantId, 'archive_id' => $archive->id]);

        return new VoucherArchiveFileDTO($stream, (int) (fstat($stream)['size'] ?? 0), $vouchers->grant);
    }

    public function withdrawOutdated(): int
    {
        // While impersonating nothing is written, and a file would not come back
        if ($this->impersonation->isActive() || ! TreasuryVoucherArchiveModel::query()->where('status', '!=', VoucherArchiveStatus::Failed->value)->exists()) {
            return 0;
        }

        return DB::transaction(function (): int {
            // Held, so one being handed over right now is waited for and looked at as it was left
            $archives = TreasuryVoucherArchiveModel::query()->where('status', '!=', VoucherArchiveStatus::Failed->value)->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (TreasuryVoucherArchiveModel $archive): bool => $archive->status === VoucherArchiveStatus::Ready && ! $this->isStillGood($archive));

            foreach ($archives as $archive) {
                $this->delete($archive);
            }

            return $archives->count();
        });
    }

    public function prune(): void
    {
        TreasuryVoucherArchiveModel::query()
            ->where('status', VoucherArchiveStatus::Pending->value)
            ->where('created_at', '<=', now()->subHours(VoucherArchiveRules::ABANDONED_AFTER_HOURS))
            ->get()
            ->each(function (TreasuryVoucherArchiveModel $archive): void {
                if ($this->giveUp($archive->id)) {
                    Log::warning('A ZIP of vouchers was given up: its job never finished', ['grant_id' => $archive->grant_id, 'archive_id' => $archive->id]);
                }
            });

        // Why one failed is of no use to anybody after that time either
        TreasuryVoucherArchiveModel::query()
            ->where('status', VoucherArchiveStatus::Failed->value)
            ->where('updated_at', '<=', now()->subDays(VoucherArchiveRules::LIFETIME_DAYS))
            ->delete();

        $this->withdrawOutdated();

        /** @var list<string> $known */
        $known = TreasuryVoucherArchiveModel::query()->whereNotNull('file')->pluck('file')->all();
        $this->files->clean($known, now()->subMinutes(VoucherArchiveRules::ORPHAN_AFTER_MINUTES));
    }

    /**
     * A new one in place of the one there was, unless that one is on its way or still good
     *
     * @return string|null its id; null when there is nothing to prepare
     */
    private function start(GrantVouchersDTO $vouchers): ?string
    {
        return DB::transaction(function () use ($vouchers): ?string {
            $archive = TreasuryVoucherArchiveModel::query()->where('grant_id', $vouchers->grantId)->lockForUpdate()->first();

            if ($archive instanceof TreasuryVoucherArchiveModel) {
                if ($archive->status === VoucherArchiveStatus::Pending || ($archive->status === VoucherArchiveStatus::Ready && $this->isGood($archive, $vouchers))) {
                    return null;
                }
                $this->delete($archive);
            }

            return TreasuryVoucherArchiveModel::query()->create(['grant_id' => $vouchers->grantId, 'status' => VoucherArchiveStatus::Pending])->id;
        });
    }

    /**
     * False when it was not on its way any more
     */
    private function giveUp(string $archiveId): bool
    {
        return TreasuryVoucherArchiveModel::query()->whereKey($archiveId)
            ->where('status', VoucherArchiveStatus::Pending->value)
            ->update(['status' => VoucherArchiveStatus::Failed->value]) > 0;
    }

    private function delete(TreasuryVoucherArchiveModel $archive): void
    {
        $file = $archive->file;
        $archive->delete();
        // Undone, the row would name a file that is gone
        DB::afterCommit(fn () => $this->files->delete($file));
    }

    private function of(string $grantId): ?TreasuryVoucherArchiveModel
    {
        return TreasuryVoucherArchiveModel::query()->where('grant_id', $grantId)->first();
    }

    private function isStillGood(TreasuryVoucherArchiveModel $archive): bool
    {
        try {
            return $this->isGood($archive, $this->vouchers->of($archive->grant_id));
        } catch (GrantNotFoundException) {
            return false;
        }
    }

    private function isGood(TreasuryVoucherArchiveModel $archive, GrantVouchersDTO $vouchers): bool
    {
        return $archive->expires_at?->isFuture() === true
            && $archive->fingerprint === $vouchers->fingerprint()
            && $this->files->exists($archive->file);
    }
}
