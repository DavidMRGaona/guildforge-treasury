<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A voucher as stored. Written only through EntryServiceInterface and VoucherServiceInterface.
 *
 * @property string $id
 * @property string $entry_id
 * @property string $url
 * @property string|null $document_number
 * @property Carbon|null $issued_on
 * @property string|null $issuer_tax_id
 * @property int $sort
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
    protected $fillable = ['entry_id', 'url', 'document_number', 'issued_on', 'issuer_tax_id', 'sort'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'sort' => 'integer',
        ];
    }
}
