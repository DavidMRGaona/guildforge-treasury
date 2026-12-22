<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A balance check as stored. Written only through BalanceCheckServiceInterface.
 *
 * @property string $id
 * @property string $account_id
 * @property string $fiscal_year_id
 * @property Carbon $checked_on
 * @property int $real_cents
 * @property int $book_cents
 * @property string|null $note
 * @property string|null $checked_by
 * @property Carbon|null $created_at
 * @property-read TreasuryAccountModel $account
 * @property-read TreasuryFiscalYearModel $fiscalYear
 * @property-read UserModel|null $checker
 */
final class TreasuryBalanceCheckModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const null UPDATED_AT = null;

    protected $table = 'treasury_balance_checks';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['account_id', 'fiscal_year_id', 'checked_on', 'real_cents', 'book_cents', 'note', 'checked_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // A calendar day: it keeps its day whatever the zones
            'checked_on' => 'date',
            'real_cents' => 'integer',
            'book_cents' => 'integer',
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
     * @return BelongsTo<TreasuryFiscalYearModel, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(TreasuryFiscalYearModel::class, 'fiscal_year_id');
    }

    /**
     * Who made it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'checked_by')->withTrashed();
    }
}
