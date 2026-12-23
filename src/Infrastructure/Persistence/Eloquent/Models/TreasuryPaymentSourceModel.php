<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A source of payments somebody asked to follow, and how the last pass over it went. Its label is
 * kept to name it while its module is off.
 *
 * @property string $type
 * @property string $label
 * @property string|null $activated_by
 * @property bool $is_passing
 * @property Carbon|null $pass_started_at
 * @property Carbon|null $pass_ended_at
 * @property string|null $pass_outcome
 * @property list<string>|null $rejected_ids
 * @property int $rejected_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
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
    protected $fillable = ['type', 'label', 'activated_by', 'is_passing', 'pass_started_at', 'pass_ended_at', 'pass_outcome', 'rejected_ids', 'rejected_count'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_passing' => 'boolean',
            'pass_started_at' => 'datetime',
            'pass_ended_at' => 'datetime',
            'rejected_ids' => 'array',
            'rejected_count' => 'integer',
        ];
    }
}
