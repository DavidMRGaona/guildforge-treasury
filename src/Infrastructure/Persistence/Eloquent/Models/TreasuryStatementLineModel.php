<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property-read TreasuryAccountModel $account
 * @property-read TreasuryStatementImportModel $import
 * @property-read TreasuryStatementLineModel|null $repeated
 * @property-read UserModel|null $discarder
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
        'discard_reason', 'discard_note', 'discarded_by', 'discarded_at',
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
        ];
    }

    public function isDiscarded(): bool
    {
        return $this->discard_reason !== null;
    }

    /**
     * Those somebody still has to do something with
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('discard_reason');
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
