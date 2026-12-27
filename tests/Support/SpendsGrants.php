<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use App\Domain\PrivateFiles\PrivateFileKind;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;

/**
 * Expenses of a grant, with vouchers. Goes with CreatesTreasury and StoresVoucherFiles.
 */
trait SpendsGrants
{
    /**
     * An expense of its activity, all of it of the grant unless told otherwise
     *
     * @param  list<Voucher>  $vouchers
     */
    protected function spent(Grant $grant, int $cents, ?int $shared = null, string $concept = 'Dados', array $vouchers = [], ?string $creditor = null, string $on = '2026-03-01', string $category = 'Premios en especie'): Entry
    {
        return app(EntryServiceInterface::class)->create($this->spending($grant, $cents, $shared ?? $cents, $concept, $creditor, $on, $category), new VoucherList($vouchers), null);
    }

    protected function spending(Grant $grant, int $cents, int $shared, string $concept, ?string $creditor = null, string $on = '2026-03-01', string $category = 'Premios en especie'): EntryDataDTO
    {
        return $this->entryData(
            cents: $cents,
            on: $on,
            categoryId: $this->usual($category),
            concept: $concept,
            counterparty: $creditor,
            activityId: $grant->activityId,
            grants: $shared === 0 ? [] : [$this->share($grant, GrantShareKind::Spent, $shared)],
        );
    }

    protected function withFile(?string $number = null, PrivateFileKind $kind = PrivateFileKind::Pdf, string $contents = '%PDF-1.4 factura'): Voucher
    {
        return new Voucher(null, null, $number, file: $this->aFile($contents, $kind));
    }

    /**
     * Others in place of those of an entry, having read them as they are now
     *
     * @param  list<Voucher>  $vouchers
     */
    protected function replaceVouchers(string $entryId, array $vouchers): void
    {
        $service = app(VoucherServiceInterface::class);
        $service->save($entryId, new VoucherList($vouchers), $service->of($entryId)->fingerprint(), null);
    }
}
