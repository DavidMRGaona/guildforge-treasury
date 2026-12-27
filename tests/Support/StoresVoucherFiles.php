<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PrivateFiles\PrivateFileKind;
use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Tests\Support\PrivateFiles\InMemoryPrivateFileStore;
use Tests\Support\PrivateFiles\PrivateFileFixtures;

/**
 * Files of vouchers, in the store the core gives every test
 */
trait StoresVoucherFiles
{
    use PrivateFileFixtures;

    /** Laravel calls it after each test, whatever else the test cleans up */
    protected function tearDownStoresVoucherFiles(): void
    {
        $this->removePrivateFileFixtures();
    }

    protected function store(): InMemoryPrivateFileStore
    {
        $store = $this->boundStore();
        $this->assertInstanceOf(InMemoryPrivateFileStore::class, $store);

        return $store;
    }

    private function boundStore(): PrivateFileStoreInterface
    {
        return app(PrivateFileStoreInterface::class);
    }

    /**
     * One stored earlier
     */
    protected function aFile(string $contents = '%PDF-1.4 factura', PrivateFileKind $kind = PrivateFileKind::Pdf): VoucherFile
    {
        $stored = $this->store()->put(VoucherFile::FOLDER, $contents, $kind);

        return new VoucherFile($stored->path, $stored->kind, $stored->bytes);
    }

    /**
     * From here on, somebody impersonates
     */
    protected function impersonating(ImpersonationMode $mode = ImpersonationMode::Simulate, ?Authenticatable $by = null): void
    {
        $this->app->instance(ImpersonationContextInterface::class, new readonly class($mode, $by) implements ImpersonationContextInterface
        {
            public function __construct(private ImpersonationMode $mode, private ?Authenticatable $by) {}

            public function isActive(): bool
            {
                return true;
            }

            public function impersonator(): ?Authenticatable
            {
                return $this->by;
            }

            public function target(): ?Authenticatable
            {
                return null;
            }

            public function mode(): ImpersonationMode
            {
                return $this->mode;
            }
        });
    }
}
