<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What another module announced of a payment, until it is dealt with. Never edited.
 *
 * @property string $id
 * @property string $source_type
 * @property string $source_id
 * @property string $notice
 * @property Carbon|null $created_at
 */
final class TreasuryPaymentNoticeModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const null UPDATED_AT = null;

    protected $table = 'treasury_payment_notices';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['source_type', 'source_id', 'notice'];
}
