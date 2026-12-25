<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing an AI app saved. Write and count them through App\AiApps\Tools\SaveLog.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $key_id
 * @property string $tool
 * @property int|null $model_id
 * @property int|null $entry_id
 * @property string|null $file_id
 * @property string $fingerprint
 * @property CarbonImmutable $created_at
 */
class AiAppSave extends Model
{
    use BelongsToSite;

    public const UPDATED_AT = null;

    protected $table = 'ss_ai_app_saves';

    protected $fillable = ['key_id', 'tool', 'model_id', 'entry_id', 'file_id', 'fingerprint'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
