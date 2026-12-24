<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An imported bank statement as stored. Written only through StatementImportServiceInterface.
 *
 * @property string $id
 * @property string $account_id
 * @property string $format
 * @property Carbon $from_on
 * @property Carbon $to_on
 * @property int|null $opening_cents
 * @property int|null $closing_cents
 * @property string|null $imported_by
 * @property Carbon|null $created_at
 * @property-read TreasuryAccountModel $account
 * @property-read UserModel|null $importer
 */
final class TreasuryStatementImportModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_statement_imports';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['account_id', 'format', 'from_on', 'to_on', 'opening_cents', 'closing_cents', 'imported_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // Calendar days: they keep their day whatever the zones
            'from_on' => 'date',
            'to_on' => 'date',
            'opening_cents' => 'integer',
            'closing_cents' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<TreasuryAccountModel, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccountModel::class, 'account_id');
    }

    /**
     * @return HasMany<TreasuryStatementLineModel, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(TreasuryStatementLineModel::class, 'import_id');
    }

    /**
     * Who imported it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function importer(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'imported_by')->withTrashed();
    }
}
