<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;

/**
 * An entry of the ledger as stored. Written only through EntryServiceInterface; the panel reads it.
 *
 * @property string $id
 * @property string $fiscal_year_id
 * @property string $kind
 * @property Carbon $occurred_on
 * @property string $account_id
 * @property string|null $to_account_id
 * @property int $amount_cents
 * @property int $effect_cents
 * @property string|null $category_id
 * @property string|null $movement
 * @property string $concept
 * @property string|null $counterparty
 * @property string|null $notes
 * @property string|null $reverses_entry_id
 * @property string|null $created_by
 * @property string|null $activity_id
 * @property string|null $payment_id
 * @property string|null $settles_pending_id
 * @property int $settled_cents
 * @property Carbon|null $forgotten_at when who paid or was paid, its notes and its vouchers went, at the end of their period
 * @property int|null $forgotten_vouchers how many it had then; null while it keeps its own, and when there was nothing to delete
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TreasuryFiscalYearModel $fiscalYear
 * @property-read TreasuryAccountModel $account
 * @property-read TreasuryAccountModel|null $toAccount
 * @property-read TreasuryCategoryModel|null $category
 * @property-read TreasuryActivityModel|null $activity
 * @property-read TreasuryPaymentModel|null $payment
 * @property-read TreasuryPendingModel|null $pending
 * @property-read TreasuryEntryModel|null $reversed
 * @property-read Collection<int, TreasuryEntryModel> $reversals
 * @property-read Collection<int, TreasuryVoucherModel> $vouchers
 * @property-read Collection<int, TreasuryStatementMatchModel> $statementMatches
 * @property-read UserModel|null $creator
 */
final class TreasuryEntryModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_entries';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'fiscal_year_id', 'kind', 'occurred_on', 'account_id', 'to_account_id', 'amount_cents', 'effect_cents', 'category_id',
        'movement', 'concept', 'counterparty', 'notes', 'reverses_entry_id', 'created_by', 'activity_id', 'payment_id',
        'settles_pending_id', 'settled_cents',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // A calendar day: it keeps its day whatever the zones
            'occurred_on' => 'date',
            'amount_cents' => 'integer',
            'effect_cents' => 'integer',
            'settled_cents' => 'integer',
            'forgotten_at' => 'datetime',
            'forgotten_vouchers' => 'integer',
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
     * @return BelongsTo<TreasuryAccountModel, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccountModel::class, 'account_id');
    }

    /**
     * @return BelongsTo<TreasuryAccountModel, $this>
     */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccountModel::class, 'to_account_id');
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
     * The payment of another module it comes from
     *
     * @return BelongsTo<TreasuryPaymentModel, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(TreasuryPaymentModel::class, 'payment_id');
    }

    /**
     * What it settles of something pending
     *
     * @return BelongsTo<TreasuryPendingModel, $this>
     */
    public function pending(): BelongsTo
    {
        return $this->belongsTo(TreasuryPendingModel::class, 'settles_pending_id');
    }

    /**
     * The one it undoes, when it is a reversal
     *
     * @return BelongsTo<self, $this>
     */
    public function reversed(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_entry_id')->orderBy('occurred_on');
    }

    /**
     * @return HasMany<TreasuryVoucherModel, $this>
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(TreasuryVoucherModel::class, 'entry_id')->orderBy('sort');
    }

    /**
     * The lines of the bank it goes with, one per account at most
     *
     * @return HasMany<TreasuryStatementMatchModel, $this>
     */
    public function statementMatches(): HasMany
    {
        return $this->hasMany(TreasuryStatementMatchModel::class, 'entry_id')->orderBy('id');
    }

    /**
     * The lines of the bank it really is: those whose entries still add up to them
     *
     * @return Collection<int, TreasuryStatementLineModel>
     */
    public function bankLines(): Collection
    {
        return $this->statementMatches
            ->map(static fn (TreasuryStatementMatchModel $match): TreasuryStatementLineModel => $match->line)
            ->filter(static fn (TreasuryStatementLineModel $line): bool => $line->isSettled())
            ->values();
    }

    /**
     * The part of it that is of each grant
     *
     * @return HasMany<TreasuryGrantShareModel, $this>
     */
    public function grantShares(): HasMany
    {
        return $this->hasMany(TreasuryGrantShareModel::class, 'entry_id')->orderBy('id');
    }

    /**
     * What settles what the opening had to be collected of some grant, and what undoes it whether it
     * leaves it pending again or not: `entries`, with `pendings.grant_id`. It all came in of the grant,
     * also what was over
     */
    public static function collectedOfGrants(): QueryBuilder
    {
        return self::query()->toBase()->from('treasury_entries as entries')
            ->join('treasury_entries as originals', static fn (JoinClause $join): JoinClause => $join->on('originals.id', '=', DB::raw('coalesce(entries.reverses_entry_id, entries.id)')))
            ->join('treasury_pendings as pendings', 'pendings.id', '=', 'originals.settles_pending_id')
            ->where('pendings.direction', PendingDirection::Receivable->value)
            ->whereNotNull('pendings.grant_id');
    }

    /**
     * Those with something of a grant: shared to it, or that settle what the opening had to be collected of it
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfGrant(Builder $query, string $grantId): Builder
    {
        return $query->where(static fn (Builder $query): Builder => $query
            ->whereHas('grantShares', static fn (Builder $shares): Builder => $shares->where('grant_id', $grantId))
            ->orWhereIn('treasury_entries.id', self::collectedOfGrants()->where('pendings.grant_id', $grantId)->select('entries.id')));
    }

    /**
     * What of an expense is still justified to a grant, once what undoes it is counted; nothing for
     * what undoes another
     */
    public function spentLeftOf(string $grantId): int
    {
        return $this->reverses_entry_id !== null ? 0 : (int) new Collection([$this, ...$this->reversals])
            ->flatMap(static fn (self $entry): Collection => $entry->grantShares)
            ->filter(static fn (TreasuryGrantShareModel $share): bool => $share->kind === GrantShareKind::Spent->value && $share->grant_id === $grantId)
            ->sum('counted_cents');
    }

    /**
     * Those a grant may take that way, as Entry::shareKinds() says
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeTakingShares(Builder $query, GrantShareKind $kind): Builder
    {
        return $query->whereNull('payment_id')->whereIn('kind', array_filter(EntryKind::cases(), static fn (EntryKind $entry): bool => in_array($kind, GrantShareKind::of($entry), true)));
    }

    /**
     * Who entered it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'created_by')->withTrashed();
    }
}
