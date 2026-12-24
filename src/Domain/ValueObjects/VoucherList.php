<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * The vouchers of an entry, in their order
 */
final readonly class VoucherList
{
    public const int MAX = 20;

    /**
     * @param  list<Voucher>  $vouchers
     *
     * @throws InvalidArgumentException when there are more than MAX
     */
    public function __construct(public array $vouchers = [])
    {
        if (count($vouchers) > self::MAX) {
            throw new InvalidArgumentException('An entry has at most '.self::MAX.' vouchers');
        }
    }

    /**
     * What tells whether somebody changed them since they were read, ids included
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize(array_map(
            static fn (Voucher $voucher): array => [$voucher->id, $voucher->url, $voucher->documentNumber, $voucher->issuedOn?->format('Y-m-d'), $voucher->issuerTaxId, $voucher->file?->path],
            $this->vouchers,
        )));
    }

    /**
     * What changes from these to others, both as stored: a voucher is the same one while it keeps
     * its id, and is named by its place
     *
     * @return list<FieldChange>
     */
    public function changesTo(self $after): array
    {
        [$before, $now] = [$this->byId(), $after->byId()];
        $places = array_flip(array_keys([...$before, ...$now]));
        $changes = [];

        foreach ($places as $id => $place) {
            [$from, $to, $name] = [$before[$id] ?? null, $now[$id] ?? null, (string) ($place + 1)];
            $changes[] = new FieldChange('voucher_file', $from?->file?->told(), $to?->file?->toldAfter($from?->file), $name);
            $changes[] = new FieldChange('voucher_url', $from?->url, $to?->url, $name);
            $changes[] = new FieldChange('voucher_document_number', $from?->documentNumber, $to?->documentNumber, $name);
            $changes[] = new FieldChange('voucher_issued_on', $from?->issuedOn?->format('Y-m-d'), $to?->issuedOn?->format('Y-m-d'), $name);
            $changes[] = new FieldChange('voucher_issuer_tax_id', $from?->issuerTaxId, $to?->issuerTaxId, $name);
        }

        return FieldChange::real($changes);
    }

    /**
     * Whether any is only a link, which may stop leading anywhere
     */
    public function anyWithoutFile(): bool
    {
        return array_any($this->vouchers, static fn (Voucher $voucher): bool => ! $voucher->file instanceof VoucherFile);
    }

    /**
     * The files of these that others do not have: what goes when others take their place
     *
     * @return list<VoucherFile>
     */
    public function filesNotIn(self $others): array
    {
        $kept = array_map(static fn (Voucher $voucher): ?string => $voucher->file?->path, $others->vouchers);
        $files = array_filter(array_map(static fn (Voucher $voucher): ?VoucherFile => $voucher->file, $this->vouchers));

        return array_values(array_filter($files, static fn (VoucherFile $file): bool => ! in_array($file->path, $kept, true)));
    }

    /**
     * @return array<string, Voucher>
     */
    private function byId(): array
    {
        $byId = [];

        foreach ($this->vouchers as $voucher) {
            $byId[(string) $voucher->id] = $voucher;
        }

        return $byId;
    }
}
