<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An account as stored. Written only through AccountServiceInterface, but for its place in the
 * list, which the panel's table changes.
 *
 * @property string $id
 * @property string $name
 * @property string $type
 * @property string|null $iban
 * @property int $sort
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TreasuryAccountModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_accounts';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'type', 'iban', 'sort', 'is_active'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** What holds an account in place, for withExists() */
    public const array HOLDERS = ['openingBalance', 'entries', 'entriesTo', 'balanceChecks', 'statementImports'];

    /**
     * What was in it when the first fiscal year started
     *
     * @return HasOne<TreasuryOpeningBalanceModel, $this>
     */
    public function openingBalance(): HasOne
    {
        return $this->hasOne(TreasuryOpeningBalanceModel::class, 'account_id');
    }

    /**
     * @return HasMany<TreasuryEntryModel, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(TreasuryEntryModel::class, 'account_id');
    }

    /**
     * The transfers that come to it
     *
     * @return HasMany<TreasuryEntryModel, $this>
     */
    public function entriesTo(): HasMany
    {
        return $this->hasMany(TreasuryEntryModel::class, 'to_account_id');
    }

    /**
     * Whether something keeps it from being deleted, but for the settings, which name accounts of
     * their own. It asks nothing more of a row read withExists(self::HOLDERS).
     */
    public function isHeld(): bool
    {
        return array_any(self::HOLDERS, function (string $holder): bool {
            $read = Str::snake($holder).'_exists';

            return $this->hasAttribute($read) ? (bool) $this->getAttribute($read) : $this->{$holder}()->exists();
        });
    }

    /**
     * @return HasMany<TreasuryBalanceCheckModel, $this>
     */
    public function balanceChecks(): HasMany
    {
        return $this->hasMany(TreasuryBalanceCheckModel::class, 'account_id');
    }

    /**
     * @return HasMany<TreasuryStatementImportModel, $this>
     */
    public function statementImports(): HasMany
    {
        return $this->hasMany(TreasuryStatementImportModel::class, 'account_id');
    }
}
