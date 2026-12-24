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
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;

/**
 * A fiscal year as stored. Written only through FiscalYearServiceInterface and
 * OpeningServiceInterface; the panel reads it.
 *
 * @property string $id
 * @property int $position
 * @property string $label
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $status
 * @property bool|null $unapproved
 * @property string|null $opened_by
 * @property Carbon|null $outdated_since
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read UserModel|null $opener
 * @property-read Collection<int, TreasuryBudgetModel> $budgets
 * @property-read TreasuryAnnualAccountsModel|null $annualAccounts
 */
final class TreasuryFiscalYearModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_fiscal_years';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['position', 'label', 'starts_on', 'ends_on', 'status', 'opened_by', 'outdated_since'];

    protected static function booted(): void
    {
        // The mark its unique index reads: one year waiting for the general assembly at most
        self::saving(static function (self $year): void {
            $year->unapproved = $year->status === FiscalYearStatus::Closed->value ? true : null;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            // Calendar days: they keep their day whatever the zones
            'starts_on' => 'date',
            'ends_on' => 'date',
            'unapproved' => 'boolean',
            'outdated_since' => 'datetime',
        ];
    }

    /**
     * Who opened it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'opened_by')->withTrashed();
    }

    /**
     * Every version of its budget, the newest first
     *
     * @return HasMany<TreasuryBudgetModel, $this>
     */
    public function budgets(): HasMany
    {
        return $this->hasMany(TreasuryBudgetModel::class, 'fiscal_year_id')->orderByDesc('version');
    }

    /**
     * What it was closed with, and its report; none while nobody wrote either
     *
     * @return HasOne<TreasuryAnnualAccountsModel, $this>
     */
    public function annualAccounts(): HasOne
    {
        return $this->hasOne(TreasuryAnnualAccountsModel::class, 'fiscal_year_id');
    }

    /**
     * The only one with opening balances of its own
     */
    public function isFirst(): bool
    {
        return $this->position === 1;
    }

    public function isApproved(): bool
    {
        return $this->status === FiscalYearStatus::Approved->value;
    }

    public function isOpen(): bool
    {
        return $this->status === FiscalYearStatus::Open->value;
    }
}
