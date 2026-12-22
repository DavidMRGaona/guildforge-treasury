<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An activity as stored. Written only through ActivityServiceInterface; the panel reads it.
 *
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $link_type
 * @property string|null $link_id
 * @property bool $is_archived
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, TreasuryBudgetModel> $budgets
 */
final class TreasuryActivityModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_activities';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'description', 'starts_on', 'ends_on', 'link_type', 'link_id', 'is_archived'];

    /**
     * @return HasMany<TreasuryEntryModel, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(TreasuryEntryModel::class, 'activity_id');
    }

    /**
     * Every version of its budget, the newest first
     *
     * @return HasMany<TreasuryBudgetModel, $this>
     */
    public function budgets(): HasMany
    {
        return $this->hasMany(TreasuryBudgetModel::class, 'activity_id')->orderByDesc('version');
    }

    public function isArchived(): bool
    {
        return $this->is_archived;
    }

    /**
     * Whether the panel offers to delete it; the service has the last word. It asks nothing more of
     * a row read withExists(['entries', 'budgets']).
     */
    public function mayBeDeleted(): bool
    {
        return ! ($this->hasAttribute('entries_exists') && $this->hasAttribute('budgets_exists')
            ? $this->getAttribute('entries_exists') || $this->getAttribute('budgets_exists')
            : $this->entries()->exists() || $this->budgets()->exists());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // Calendar days: they keep their day whatever the zones
            'starts_on' => 'date',
            'ends_on' => 'date',
            'is_archived' => 'boolean',
        ];
    }
}
