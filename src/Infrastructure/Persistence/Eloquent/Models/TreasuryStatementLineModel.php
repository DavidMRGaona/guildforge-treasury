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
use Illuminate\Support\Carbon;

/**
 * A line of a bank statement as stored. Written only through the services of the statements.
 *
 * @property string $id
 * @property string $import_id
 * @property string $account_id
 * @property int $position
 * @property Carbon $occurred_on
 * @property Carbon|null $value_on
 * @property int $amount_cents
 * @property int|null $balance_cents
 * @property string|null $text
 * @property string $text_key
 * @property string|null $repeats_line_id
 * @property string|null $discard_reason
 * @property string|null $discard_note
 * @property string|null $discarded_by
 * @property Carbon|null $discarded_at
 * @property bool $is_loose
 * @property-read int|null $matched_cents what the entries matched do to its account, read with matchedCents()
 * @property-read TreasuryAccountModel $account
 * @property-read TreasuryStatementImportModel $import
 * @property-read TreasuryStatementLineModel|null $repeated
 * @property-read UserModel|null $discarder
 * @property-read Collection<int, TreasuryStatementMatchModel> $matches
 */
final class TreasuryStatementLineModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_statement_lines';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'import_id', 'account_id', 'position', 'occurred_on', 'value_on', 'amount_cents', 'balance_cents', 'text', 'text_key', 'repeats_line_id',
        'discard_reason', 'discard_note', 'discarded_by', 'discarded_at', 'is_loose',
    ];

    /**
     * It never leaves in an array: it names people
     *
     * @var list<string>
     */
    protected $hidden = ['text', 'text_key'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            // Calendar days: they keep their day whatever the zones
            'occurred_on' => 'date',
            'value_on' => 'date',
            'amount_cents' => 'integer',
            'balance_cents' => 'integer',
            'discarded_at' => 'datetime',
            'is_loose' => 'boolean',
            'matched_cents' => 'integer',
        ];
    }

    public function isDiscarded(): bool
    {
        return $this->discard_reason !== null;
    }

    /**
     * Whether the entries it is matched with still say what the bank says
     */
    public function isSettled(): bool
    {
        // A list reads it with its lines; one line alone asks for it
        return array_key_exists('matched_cents', $this->attributes)
            ? $this->matched_cents === $this->amount_cents
            : self::query()->whereKey($this->id)->settled()->exists();
    }

    /**
     * Those somebody still has to do something with: with no entry, or with some that do not add up
     * to it, as a payment that changed at its source. Worked out each time against the ledger, so
     * whoever writes an entry has nothing to tell here.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('discard_reason')->where('amount_cents', '!=', self::matchedCents());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSettled(Builder $query): Builder
    {
        return $query->where('amount_cents', self::matchedCents());
    }

    /**
     * What the entries matched with a line do to its account, zero without any: a line of zero is
     * never imported
     *
     * @return Builder<TreasuryStatementMatchModel>
     */
    public static function matchedCents(): Builder
    {
        return TreasuryStatementMatchModel::query()
            ->join('treasury_entries as matched', 'matched.id', '=', 'treasury_statement_matches.entry_id')
            ->whereColumn('treasury_statement_matches.line_id', 'treasury_statement_lines.id')
            // A transfer does the opposite to the account it goes to. One moved to another account does nothing to this
            ->selectRaw('coalesce(sum(case when matched.account_id = treasury_statement_matches.account_id then matched.effect_cents when matched.to_account_id = treasury_statement_matches.account_id then -matched.effect_cents else 0 end), 0)');
    }

    /**
     * @return HasMany<TreasuryStatementMatchModel, $this>
     */
    public function matches(): HasMany
    {
        return $this->hasMany(TreasuryStatementMatchModel::class, 'line_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<TreasuryAccountModel, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccountModel::class, 'account_id');
    }

    /**
     * @return BelongsTo<TreasuryStatementImportModel, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(TreasuryStatementImportModel::class, 'import_id');
    }

    /**
     * The one it may be again
     *
     * @return BelongsTo<self, $this>
     */
    public function repeated(): BelongsTo
    {
        return $this->belongsTo(self::class, 'repeats_line_id');
    }

    /**
     * Who discarded it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function discarder(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'discarded_by')->withTrashed();
    }
}
