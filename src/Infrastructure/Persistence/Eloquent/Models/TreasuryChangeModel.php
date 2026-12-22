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
 * One recorded change. Written only through ChangeLogInterface; the panel reads it.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $action
 * @property list<array{field: string, name: string|null, from: string|null, to: string|null}> $changes
 * @property string|null $actor_id
 * @property Carbon|null $created_at
 * @property-read UserModel|null $actor
 */
final class TreasuryChangeModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const null UPDATED_AT = null;

    protected $table = 'treasury_changes';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['subject_type', 'subject_id', 'action', 'changes', 'actor_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['changes' => 'array'];
    }

    /**
     * Who did it, read when shown, deactivated accounts included
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id')->withTrashed();
    }
}
