<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * A grant as stored. Written only through GrantServiceInterface; the panel reads it.
 *
 * @property string $id
 * @property string $granter
 * @property string $reference
 * @property string|null $purpose
 * @property string $activity_id
 * @property string $status
 * @property int|null $requested_cents
 * @property int|null $granted_cents
 * @property Carbon|null $granted_on
 * @property Carbon|null $runs_from
 * @property Carbon|null $runs_until
 * @property Carbon|null $justify_by
 * @property string|null $report
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TreasuryActivityModel $activity
 */
final class TreasuryGrantModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    /** What keeps it from being deleted, for withExists() */
    public const array USES = ['shares', 'pendings'];

    protected $table = 'treasury_grants';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'granter', 'reference', 'purpose', 'activity_id', 'status', 'requested_cents', 'granted_cents',
        'granted_on', 'runs_from', 'runs_until', 'justify_by', 'report', 'notes',
    ];

    /**
     * @return BelongsTo<TreasuryActivityModel, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(TreasuryActivityModel::class, 'activity_id');
    }

    /**
     * @return HasMany<TreasuryGrantShareModel, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(TreasuryGrantShareModel::class, 'grant_id');
    }

    /**
     * What it pays for and is still pending
     *
     * @return HasMany<TreasuryPendingModel, $this>
     */
    public function pendings(): HasMany
    {
        return $this->hasMany(TreasuryPendingModel::class, 'grant_id');
    }

    public function label(): string
    {
        return Grant::labelOf($this->granter, $this->reference);
    }

    /**
     * What was granted, while it is so: one rejected, or set back to requested, may keep the amount it had
     */
    public function granted(): ?Money
    {
        return $this->granted_cents !== null && GrantStatus::from($this->status)->wasGranted() ? Money::fromCents($this->granted_cents) : null;
    }

    /**
     * Whether the panel offers to delete it; the service has the last word. It asks nothing more of
     * a row read withExists(self::USES).
     */
    public function mayBeDeleted(): bool
    {
        return array_all(self::USES, fn (string $use): bool => ! ($this->hasAttribute($use.'_exists') ? $this->getAttribute($use.'_exists') : $this->{$use}()->exists()));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_cents' => 'integer',
            'granted_cents' => 'integer',
            // Calendar days: they keep their day whatever the zones
            'granted_on' => 'date',
            'runs_from' => 'date',
            'runs_until' => 'date',
            'justify_by' => 'date',
        ];
    }
}
