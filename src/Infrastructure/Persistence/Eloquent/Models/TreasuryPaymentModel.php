<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A payment of another module as stored. Written only through PaymentFollowerInterface; the panel
 * reads it. Never who paid: PayersInterface asks its source.
 *
 * @property string $id
 * @property string $source_type
 * @property string $source_id
 * @property string $state
 * @property string|null $waits_for
 * @property int|null $amount_cents
 * @property Carbon|null $paid_on
 * @property string|null $method
 * @property string|null $concept
 * @property string|null $account_id
 * @property Carbon|null $unavailable_since
 * @property Carbon|null $kept_at
 * @property Carbon|null $seen_at
 * @property string|null $settled_pending_id
 * @property bool $settled_whole
 * @property int|null $waiting_cents
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TreasuryPaymentSourceModel|null $source
 * @property-read Collection<int, TreasuryVoucherModel> $vouchers
 */
final class TreasuryPaymentModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_payments';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'source_type', 'source_id', 'state', 'waits_for', 'amount_cents', 'paid_on', 'method', 'concept', 'account_id',
        'unavailable_since', 'kept_at', 'seen_at', 'settled_pending_id', 'settled_whole', 'waiting_cents',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'settled_whole' => 'boolean',
            'waiting_cents' => 'integer',
            // A calendar day: it keeps its day whatever the zones
            'paid_on' => 'date',
            'unavailable_since' => 'datetime',
            'kept_at' => 'datetime',
            'seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<TreasuryPaymentSourceModel, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(TreasuryPaymentSourceModel::class, 'source_type', 'type');
    }

    /**
     * Those that wait with it while no entry says it
     *
     * @return HasMany<TreasuryVoucherModel, $this>
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(TreasuryVoucherModel::class, 'payment_id')->orderBy('sort');
    }
}
