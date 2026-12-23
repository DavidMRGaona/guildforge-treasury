<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\Enums\BudgetStatus;

/**
 * A version of a budget as stored. Written only through BudgetServiceInterface; the panel reads it.
 *
 * @property string $id
 * @property string|null $fiscal_year_id
 * @property string|null $activity_id
 * @property int $version
 * @property string $status
 * @property Carbon|null $assembly_on
 * @property string|null $minutes
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, TreasuryBudgetLineModel> $lines
 * @property-read UserModel|null $decider
 */
final class TreasuryBudgetModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_budgets';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['fiscal_year_id', 'activity_id', 'version', 'status', 'assembly_on', 'minutes', 'decided_by', 'decided_at'];

    /**
     * @return HasMany<TreasuryBudgetLineModel, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(TreasuryBudgetLineModel::class, 'budget_id');
    }

    /**
     * Who approved or fixed it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'decided_by')->withTrashed();
    }

    public function isDraft(): bool
    {
        return $this->status === BudgetStatus::Draft->value;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            // A calendar day: it keeps its day whatever the zones
            'assembly_on' => 'date',
            'decided_at' => 'datetime',
        ];
    }
}
