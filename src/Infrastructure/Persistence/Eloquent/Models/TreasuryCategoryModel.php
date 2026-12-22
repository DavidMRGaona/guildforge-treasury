<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string $type
 * @property string|null $equity_kind
 * @property string|null $model_line
 * @property bool $is_prize
 * @property bool $is_active
 * @property string|null $reserved
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TreasuryCategoryModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_categories';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'type', 'equity_kind', 'model_line', 'is_prize', 'is_active', 'reserved'];

    /**
     * What was left of it when the first fiscal year started
     *
     * @return HasOne<TreasuryOpeningEquityModel, $this>
     */
    public function opening(): HasOne
    {
        return $this->hasOne(TreasuryOpeningEquityModel::class, 'category_id');
    }

    /**
     * @return HasMany<TreasuryEntryModel, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(TreasuryEntryModel::class, 'category_id');
    }

    /**
     * What the budgets expect of it, drafts included
     *
     * @return HasMany<TreasuryBudgetLineModel, $this>
     */
    public function budgetLines(): HasMany
    {
        return $this->hasMany(TreasuryBudgetLineModel::class, 'category_id');
    }

    /**
     * Whether the panel offers to delete it; the service has the last word. It asks nothing more of
     * a row read withExists(['opening', 'entries', 'budgetLines']), and never minds whether the rest of the row
     * makes sense.
     */
    public function mayBeDeleted(): bool
    {
        $isHeld = $this->hasAttribute('opening_exists') && $this->hasAttribute('entries_exists') && $this->hasAttribute('budget_lines_exists')
            ? $this->getAttribute('opening_exists') || $this->getAttribute('entries_exists') || $this->getAttribute('budget_lines_exists')
            : $this->opening()->exists() || $this->entries()->exists() || $this->budgetLines()->exists();

        return $this->reserved === null && ! $isHeld;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_prize' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
