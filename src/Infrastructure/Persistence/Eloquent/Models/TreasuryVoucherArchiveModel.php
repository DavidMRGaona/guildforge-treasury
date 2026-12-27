<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\Enums\VoucherArchiveStatus;

/**
 * The ZIP of the vouchers of a grant, one at most for each. Written only through
 * VoucherArchivesInterface and the job that prepares it. It does not say who asked for it.
 *
 * @property string $id
 * @property string $grant_id
 * @property VoucherArchiveStatus $status
 * @property string|null $file its random name, once it is ready
 * @property string|null $fingerprint of what is in it
 * @property list<string>|null $unreadable ids of the vouchers whose file could not be read
 * @property bool $is_store_down
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TreasuryVoucherArchiveModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_voucher_archives';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['grant_id', 'status', 'file', 'fingerprint', 'unreadable', 'is_store_down', 'expires_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => VoucherArchiveStatus::class,
            'unreadable' => 'array',
            'is_store_down' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }
}
