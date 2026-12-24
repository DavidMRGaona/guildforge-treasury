<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\PrivateFiles\PrivateFileKind;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;

/**
 * A voucher as stored. Written only through EntryServiceInterface and VoucherServiceInterface.
 *
 * @property string $id
 * @property string|null $entry_id null while it waits with its payment
 * @property string|null $payment_id the one it waits with, once its entry left the ledger
 * @property string|null $left_entry_id the entry it was of, while it waits: not in the ledger any more
 * @property string|null $url
 * @property string|null $document_number
 * @property Carbon|null $issued_on
 * @property string|null $issuer_tax_id
 * @property int $sort
 * @property string|null $file_path where the core's private store keeps it: never shown
 * @property string|null $file_kind
 * @property int|null $file_bytes
 * @property-read TreasuryEntryModel|null $entry
 * @property-read TreasuryPaymentModel|null $payment
 */
final class TreasuryVoucherModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_vouchers';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['entry_id', 'payment_id', 'left_entry_id', 'url', 'document_number', 'issued_on', 'issuer_tax_id', 'sort', 'file_path', 'file_kind', 'file_bytes'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'sort' => 'integer',
            'file_bytes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<TreasuryEntryModel, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(TreasuryEntryModel::class, 'entry_id');
    }

    /**
     * @return BelongsTo<TreasuryPaymentModel, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(TreasuryPaymentModel::class, 'payment_id');
    }

    public function voucher(): Voucher
    {
        return new Voucher(
            $this->id,
            $this->url,
            $this->document_number,
            $this->issued_on === null ? null : new DateTimeImmutable($this->issued_on->format('Y-m-d')),
            $this->issuer_tax_id,
            $this->file(),
        );
    }

    public function file(): ?VoucherFile
    {
        return $this->file_path === null ? null : new VoucherFile($this->file_path, PrivateFileKind::from((string) $this->file_kind), (int) $this->file_bytes);
    }
}
