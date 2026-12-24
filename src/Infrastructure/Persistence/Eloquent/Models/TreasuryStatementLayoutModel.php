<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;

/**
 * Which column of the sheets of the bank of an account holds what
 *
 * @property string $account_id
 * @property array<array-key, mixed> $columns
 */
final class TreasuryStatementLayoutModel extends Model
{
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_statement_layouts';

    protected $primaryKey = 'account_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['account_id', 'columns'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['columns' => 'array'];
    }
}
