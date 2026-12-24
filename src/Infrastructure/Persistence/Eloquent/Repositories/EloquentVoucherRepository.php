<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Modules\Treasury\Application\Services\VoucherFilesInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;

final readonly class EloquentVoucherRepository implements VoucherRepositoryInterface
{
    public function __construct(
        private VoucherFilesInterface $files,
    ) {}

    public function of(string $entryId): VoucherList
    {
        return new VoucherList(array_values(TreasuryVoucherModel::query()
            ->where('entry_id', $entryId)
            ->orderBy('sort')
            ->get()
            ->map(static fn (TreasuryVoucherModel $row): Voucher => $row->voucher())
            ->all()));
    }

    public function replace(string $entryId, VoucherList $vouchers): void
    {
        $stored = TreasuryVoucherModel::query()->where('entry_id', $entryId)->get()->toBase()->keyBy('id');
        $before = new VoucherList(array_values($stored->map(static fn (TreasuryVoucherModel $row): Voucher => $row->voucher())->all()));

        foreach ($vouchers->vouchers as $sort => $voucher) {
            // Taken out as it is used: the same id given twice names it only once
            $row = $voucher->id === null ? null : $stored->pull($voucher->id);

            ($row ?? new TreasuryVoucherModel)->fill([
                'entry_id' => $entryId,
                'url' => $voucher->url,
                'document_number' => $voucher->documentNumber,
                'issued_on' => $voucher->issuedOn?->format('Y-m-d'),
                'issuer_tax_id' => $voucher->issuerTaxId,
                'sort' => $sort,
                'file_path' => $voucher->file?->path,
                'file_kind' => $voucher->file?->kind->value,
                'file_bytes' => $voucher->file?->bytes,
            ])->save();
        }

        $stored->each(static fn (TreasuryVoucherModel $row): ?bool => $row->delete());

        foreach ($before->filesNotIn($vouchers) as $file) {
            $this->files->release($file);
        }
    }
}
