<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A source of payments somebody asked to follow, and how the last pass over it went. Its label is
 * kept to name it while its module is off.
 *
 * @property string $type
 * @property string $label
 * @property string|null $activated_by
 * @property Carbon|null $pass_started_at
 * @property Carbon|null $pass_ended_at
 * @property string|null $pass_outcome
 * @property list<string>|null $rejected_ids
 * @property int $rejected_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read UserModel|null $activator
 */
final class TreasuryPaymentSourceModel extends Model
{
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_payment_sources';

    protected $primaryKey = 'type';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['type', 'label', 'activated_by', 'pass_started_at', 'pass_ended_at', 'pass_outcome', 'rejected_ids', 'rejected_count'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pass_started_at' => 'datetime',
            'pass_ended_at' => 'datetime',
            'rejected_ids' => 'array',
            'rejected_count' => 'integer',
        ];
    }

    /**
     * Who asked to follow it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function activator(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'activated_by')->withTrashed();
    }
}
