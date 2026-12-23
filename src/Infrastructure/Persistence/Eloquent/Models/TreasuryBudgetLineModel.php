<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a budget expects of a category
 *
 * @property string $id
 * @property string $budget_id
 * @property string $category_id
 * @property string|null $category_name
 * @property int $amount_cents
 * @property-read TreasuryCategoryModel $category
 */
final class TreasuryBudgetLineModel extends Model
{
    use HasUuids;

    protected $table = 'treasury_budget_lines';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['budget_id', 'category_id', 'category_name', 'amount_cents'];

    /**
     * @return BelongsTo<TreasuryCategoryModel, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(TreasuryCategoryModel::class, 'category_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}
