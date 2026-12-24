<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Treasury\Application\Services\VoucherFilesInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;

final readonly class EloquentVoucherRepository implements VoucherRepositoryInterface
{
    public function __construct(
        private VoucherFilesInterface $files,
    ) {}

    public function of(string $entryId): VoucherList
    {
        return $this->listOf(TreasuryVoucherModel::query()->where('entry_id', $entryId)->orderBy('sort')->get()->toBase());
    }

    public function replace(string $entryId, VoucherList $vouchers): void
    {
        $stored = TreasuryVoucherModel::query()->where('entry_id', $entryId)->get()->toBase()->keyBy('id');
        $before = $this->listOf($stored);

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

        $this->release($before->filesNotIn($vouchers));
    }

    public function keepFor(string $paymentId, string $entryId): void
    {
        $this->move(TreasuryVoucherModel::query()->where('entry_id', $entryId), entryId: null, paymentId: $paymentId);
    }

    public function giveBack(string $paymentId, string $entryId): VoucherList
    {
        $this->move(TreasuryVoucherModel::query()->where('payment_id', $paymentId), $entryId, paymentId: null);

        return $this->of($entryId);
    }

    public function dropKept(string $paymentId): void
    {
        $kept = TreasuryVoucherModel::query()->where('payment_id', $paymentId)->get()->toBase();
        $kept->each(static fn (TreasuryVoucherModel $row): ?bool => $row->delete());
        $this->release($this->listOf($kept)->filesNotIn(new VoucherList));
    }

    /**
     * @param  Builder<TreasuryVoucherModel>  $which
     */
    private function move(Builder $which, ?string $entryId, ?string $paymentId): void
    {
        $which->get()->toBase()->each(static fn (TreasuryVoucherModel $row): bool => $row->fill(['entry_id' => $entryId, 'payment_id' => $paymentId])->save());
    }

    /**
     * @param  list<VoucherFile>  $files
     */
    private function release(array $files): void
    {
        foreach ($files as $file) {
            $this->files->release($file);
        }
    }

    /**
     * @param  Collection<array-key, TreasuryVoucherModel>  $rows
     */
    private function listOf(Collection $rows): VoucherList
    {
        return new VoucherList(array_values($rows->map(static fn (TreasuryVoucherModel $row): Voucher => $row->voucher())->all()));
    }
}
