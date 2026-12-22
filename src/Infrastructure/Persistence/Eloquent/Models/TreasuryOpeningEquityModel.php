<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $fiscal_year_id
 * @property string $category_id
 * @property int $amount_cents
 * @property int $sort
 * @property-read TreasuryCategoryModel $category
 */
final class TreasuryOpeningEquityModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_opening_equity';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['fiscal_year_id', 'category_id', 'amount_cents', 'sort'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'sort' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<TreasuryCategoryModel, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(TreasuryCategoryModel::class, 'category_id');
    }
}
