<?php

namespace Modules\Frontend;

use App\Sites\BelongsToSite;
use Illuminate\Database\Eloquent\Model;

/**
 * One address that showed something before. It names either the entry that
 * was there, or the address the owner wrote for it.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $path As OldAddresses::tidy() leaves it.
 * @property int|null $model_id
 * @property int|null $entry_id
 * @property string|null $target
 */
class OldAddress extends Model
{
    use BelongsToSite;

    public const UPDATED_AT = null;

    protected $table = 'ss_old_addresses';

    protected $fillable = ['path', 'model_id', 'entry_id', 'target'];

    protected function casts(): array
    {
        return [
            'model_id' => 'integer',
            'entry_id' => 'integer',
        ];
    }
}
