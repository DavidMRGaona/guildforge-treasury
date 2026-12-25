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
 * The annual accounts of a fiscal year as stored. Written only through ClosingServiceInterface.
 *
 * @property string $id
 * @property string $fiscal_year_id
 * @property string|null $report
 * @property int|null $inventory_cents
 * @property string|null $inventory_reference
 * @property string|null $figures JSON, read by AnnualAccounts::fromJson()
 * @property string|null $closed_by
 * @property Carbon|null $closed_at
 * @property Carbon|null $assembly_on
 * @property string|null $minutes
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $names_removed_at when a name was last taken out of them, which changes no figure
 * @property-read UserModel|null $closer
 * @property-read UserModel|null $approver
 */
final class TreasuryAnnualAccountsModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_annual_accounts';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'fiscal_year_id', 'report', 'inventory_cents', 'inventory_reference', 'figures', 'closed_by', 'closed_at',
        'assembly_on', 'minutes', 'approved_by', 'approved_at', 'names_removed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'inventory_cents' => 'integer',
            'closed_at' => 'datetime',
            // A calendar day: it keeps its day whatever the zones
            'assembly_on' => 'date',
            'approved_at' => 'datetime',
            'names_removed_at' => 'datetime',
        ];
    }

    /**
     * Who closed it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'closed_by')->withTrashed();
    }

    /**
     * Who wrote down that it was approved
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'approved_by')->withTrashed();
    }
}
