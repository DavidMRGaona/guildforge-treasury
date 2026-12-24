<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use Closure;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\DTOs\VoucherDraftDTO;
use Modules\Treasury\Application\Services\VoucherFilesInterface;
use Modules\Treasury\Domain\Exceptions\VoucherFileRefusedException;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Throwable;

final readonly class VoucherFiles implements VoucherFilesInterface
{
    public function __construct(
        private PrivateFileStoreInterface $store,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function storing(array $drafts, Closure $write): mixed
    {
        if (count(array_filter($drafts, static fn (VoucherDraftDTO $draft): bool => $draft->upload !== null)) > self::MAX_NEW) {
            throw VoucherFileRefusedException::tooMany();
        }

        $new = [];

        try {
            $vouchers = [];

            foreach ($drafts as $place => $draft) {
                $file = $draft->file;

                if ($draft->upload !== null) {
                    $file = $new[] = $this->store($draft->upload, $place);
                }

                $vouchers[] = new Voucher($draft->id, $draft->url, $draft->documentNumber, $draft->issuedOn, $draft->issuerTaxId, $file);
            }

            return $write(new VoucherList($vouchers));
        } catch (Throwable $failure) {
            foreach ($new as $file) {
                $this->letGo($file);
            }

            throw $failure;
        }
    }

    public function release(VoucherFile $file): void
    {
        if (! $this->impersonation->isActive()) {
            $this->store->release($file->path);
        }
    }

    private function store(#[\SensitiveParameter] string $upload, int $place): VoucherFile
    {
        try {
            $stored = $this->store->store($upload, VoucherFile::FOLDER, VoucherFile::KINDS, VoucherFile::MAX_BYTES);
        } catch (PrivateFileRefusedException|PrivateFileUnavailableException $refused) {
            throw VoucherFileRefusedException::by($refused, $place);
        }

        return new VoucherFile($stored->path, $stored->kind, $stored->bytes);
    }

    /**
     * One stored for nothing. It never hides why nothing was saved: a file that cannot be let go of
     * now shows as unused in the media library.
     */
    private function letGo(VoucherFile $file): void
    {
        try {
            $this->release($file);
        } catch (Throwable $failure) {
            Log::warning('The file of a voucher was left unused after a failed save', ['path' => $file->path, 'exception' => $failure::class]);
        }
    }
}
