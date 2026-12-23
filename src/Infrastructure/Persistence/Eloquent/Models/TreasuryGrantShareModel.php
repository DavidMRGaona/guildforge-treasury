<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The part of an entry that is of a grant, as stored. Written only with its entry.
 *
 * @property string $id
 * @property string $entry_id
 * @property string $grant_id
 * @property string $kind
 * @property int $amount_cents
 * @property int $counted_cents
 * @property-read TreasuryEntryModel $entry
 * @property-read TreasuryGrantModel $grant
 */
final class TreasuryGrantShareModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_grant_shares';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['entry_id', 'grant_id', 'kind', 'amount_cents', 'counted_cents'];

    /**
     * @return BelongsTo<TreasuryEntryModel, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(TreasuryEntryModel::class, 'entry_id');
    }

    /**
     * @return BelongsTo<TreasuryGrantModel, $this>
     */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(TreasuryGrantModel::class, 'grant_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'counted_cents' => 'integer'];
    }
}
