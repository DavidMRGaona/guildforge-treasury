<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string $type
 * @property string|null $equity_kind
 * @property string|null $model_line
 * @property bool $is_prize
 * @property bool $is_active
 * @property string|null $reserved
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TreasuryCategoryModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'treasury_categories';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'type', 'equity_kind', 'model_line', 'is_prize', 'is_active', 'reserved'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_prize' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
