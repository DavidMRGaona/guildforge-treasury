<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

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

    /** What keeps it from being deleted, for withExists() */
    public const array USES = ['opening', 'entries', 'budgetLines', 'pendings', 'writeOffs'];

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
     * What counts in it and was pending when some year ended
     *
     * @return HasMany<TreasuryPendingModel, $this>
     */
    public function pendings(): HasMany
    {
        return $this->hasMany(TreasuryPendingModel::class, 'category_id');
    }

    /**
     * What was given up and counts in it
     *
     * @return HasMany<TreasuryWriteOffModel, $this>
     */
    public function writeOffs(): HasMany
    {
        return $this->hasMany(TreasuryWriteOffModel::class, 'category_id');
    }

    /**
     * Whether the panel offers to delete it; the service has the last word. It asks nothing more of
     * a row read withExists(self::USES), and never minds whether the rest of the row
     * makes sense.
     */
    public function mayBeDeleted(): bool
    {
        return $this->reserved === null && array_all(self::USES, function (string $use): bool {
            $read = Str::snake($use).'_exists';

            return ! ($this->hasAttribute($read) ? $this->getAttribute($read) : $this->{$use}()->exists());
        });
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
