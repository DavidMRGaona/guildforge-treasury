<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Something pending as stored. Written only through OpeningServiceInterface, those of the opening, and
 * PendingServiceInterface, those of a closing; the panel reads it.
 *
 * @property string $id
 * @property string $fiscal_year_id
 * @property string $origin
 * @property string $direction
 * @property string $concept
 * @property int $amount_cents
 * @property int $sort
 * @property string|null $category_id
 * @property string|null $activity_id
 * @property string|null $grant_id
 * @property-read TreasuryFiscalYearModel $fiscalYear
 * @property-read TreasuryCategoryModel|null $category
 * @property-read TreasuryActivityModel|null $activity
 * @property-read TreasuryGrantModel|null $grant
 * @property-read Collection<int, TreasuryEntryModel> $entries
 * @property-read Collection<int, TreasuryWriteOffModel> $writeOffs
 */
final class TreasuryPendingModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    /** What is left of it, for whereRaw() and selectRaw(): what entries settled and what was given up taken away */
    private const string LEFT = 'treasury_pendings.amount_cents'
        .' - (select coalesce(abs(sum(entries.settled_cents)), 0) from treasury_entries entries where entries.settles_pending_id = treasury_pendings.id)'
        .' - (select coalesce(sum(offs.amount_cents), 0) from treasury_write_offs offs where offs.pending_id = treasury_pendings.id)';

    private const string UNDOABLE = 'writeOffs as undoable_exists';

    protected $table = 'treasury_pendings';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['fiscal_year_id', 'origin', 'direction', 'concept', 'amount_cents', 'sort', 'category_id', 'activity_id', 'grant_id'];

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
     * @return BelongsTo<TreasuryActivityModel, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(TreasuryActivityModel::class, 'activity_id');
    }

    /**
     * @return BelongsTo<TreasuryGrantModel, $this>
     */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(TreasuryGrantModel::class, 'grant_id');
    }

    /**
     * Those that settle it, their reversals included
     *
     * @return HasMany<TreasuryEntryModel, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(TreasuryEntryModel::class, 'settles_pending_id')->orderBy('occurred_on')->orderBy('id');
    }

    /**
     * @return HasMany<TreasuryWriteOffModel, $this>
     */
    public function writeOffs(): HasMany
    {
        return $this->hasMany(TreasuryWriteOffModel::class, 'pending_id')->orderBy('id');
    }

    /**
     * With what is left of each, read by left()
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithLeft(Builder $query): Builder
    {
        return $query->addSelect('treasury_pendings.*')->selectRaw(self::LEFT.' as left_cents');
    }

    /**
     * Those with something left
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereRaw(self::LEFT.' > 0');
    }

    /**
     * What the first year opened with still to be collected
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfOpeningToCollect(Builder $query): Builder
    {
        return $query->where('origin', PendingOrigin::Opening->value)->where('direction', PendingDirection::Receivable->value);
    }

    /**
     * What the opening had to be paid
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfOpeningToPay(Builder $query): Builder
    {
        return $query->where('origin', PendingOrigin::Opening->value)->where('direction', PendingDirection::Payable->value);
    }

    /**
     * As PendingItem::isLeftOfAGrant()
     */
    public function isLeftOfAGrant(): bool
    {
        return $this->isOfOpening() && ! $this->isReceivable() && $this->grant_id !== null;
    }

    /**
     * What is left to collect or to pay
     */
    public function left(): Money
    {
        // No cast for it: with one, hasAttribute() says it is there though it was never read
        $read = $this->hasAttribute('left_cents') ? $this->getAttribute('left_cents') : self::query()->withLeft()->findOrFail($this->id)->getAttribute('left_cents');

        return Money::fromCents(is_numeric($read) ? (int) $read : 0);
    }

    /**
     * With what the panel asks of each row: what is left, whether it may be deleted and whether
     * something given up may still be undone
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForPanel(Builder $query): Builder
    {
        return $query->withLeft()->withExists(['entries', 'writeOffs', self::UNDOABLE => $this->ofOpenYears(...)]);
    }

    /**
     * Whether the panel offers to delete it; the service has the last word. It asks nothing more of a
     * row read forPanel().
     */
    public function mayBeDeleted(): bool
    {
        return ! ($this->hasAttribute('entries_exists') ? $this->getAttribute('entries_exists') : $this->entries()->exists())
            && ! ($this->hasAttribute('write_offs_exists') ? $this->getAttribute('write_offs_exists') : $this->writeOffs()->exists());
    }

    /**
     * Whether something was given up of it in a year still open
     */
    public function mayUndoWriteOff(): bool
    {
        return (bool) ($this->hasAttribute('undoable_exists') ? $this->getAttribute('undoable_exists') : $this->writeOffs()->tap($this->ofOpenYears(...))->exists());
    }

    public function isOfOpening(): bool
    {
        return $this->origin === PendingOrigin::Opening->value;
    }

    public function isReceivable(): bool
    {
        return $this->direction === PendingDirection::Receivable->value;
    }

    /**
     * @template TBuilder of Builder<TreasuryWriteOffModel>|HasMany<TreasuryWriteOffModel, self>
     *
     * @param  TBuilder  $writeOffs
     * @return TBuilder
     */
    private function ofOpenYears(Builder|HasMany $writeOffs): Builder|HasMany
    {
        return $writeOffs->whereHas('fiscalYear', static fn (Builder $years): Builder => $years->where('status', FiscalYearStatus::Open->value));
    }
}
