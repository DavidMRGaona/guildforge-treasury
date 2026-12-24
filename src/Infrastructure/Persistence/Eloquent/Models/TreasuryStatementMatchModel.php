<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The match of a line of a statement with an entry, as stored. Written only through
 * StatementMatchServiceInterface.
 *
 * @property string $id
 * @property string $line_id
 * @property string $entry_id
 * @property string $account_id
 * @property bool $is_entered
 * @property string|null $matched_by
 * @property-read TreasuryStatementLineModel $line
 * @property-read TreasuryEntryModel $entry
 * @property-read UserModel|null $matcher
 */
final class TreasuryStatementMatchModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_statement_matches';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['line_id', 'entry_id', 'account_id', 'is_entered', 'matched_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_entered' => 'boolean'];
    }

    /**
     * @return BelongsTo<TreasuryStatementLineModel, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(TreasuryStatementLineModel::class, 'line_id');
    }

    /**
     * @return BelongsTo<TreasuryEntryModel, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(TreasuryEntryModel::class, 'entry_id');
    }

    /**
     * Who matched them, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function matcher(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'matched_by')->withTrashed();
    }
}
