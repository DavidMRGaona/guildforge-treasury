<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What was given up of something pending, as stored. Written only through PendingServiceInterface.
 *
 * @property string $id
 * @property string $pending_id
 * @property string $fiscal_year_id
 * @property string $category_id
 * @property int $amount_cents
 * @property string $reason
 * @property string|null $created_by
 * @property-read TreasuryPendingModel $pending
 * @property-read TreasuryFiscalYearModel $fiscalYear
 * @property-read TreasuryCategoryModel $category
 * @property-read UserModel|null $creator
 */
final class TreasuryWriteOffModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_write_offs';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['pending_id', 'fiscal_year_id', 'category_id', 'amount_cents', 'reason', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }

    /**
     * @return BelongsTo<TreasuryPendingModel, $this>
     */
    public function pending(): BelongsTo
    {
        return $this->belongsTo(TreasuryPendingModel::class, 'pending_id');
    }

    /**
     * @return BelongsTo<TreasuryFiscalYearModel, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(TreasuryFiscalYearModel::class, 'fiscal_year_id');
    }

    /**
     * @return BelongsTo<TreasuryCategoryModel, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(TreasuryCategoryModel::class, 'category_id');
    }

    /**
     * Who gave it up, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'created_by')->withTrashed();
    }
}
