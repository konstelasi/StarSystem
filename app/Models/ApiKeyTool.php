<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One tool of a module that one key may use. Read and write them through
 * App\AiApps\Tools\KeyTools.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $key_id
 * @property string $module
 * @property string $tool
 * @property string $title
 * @property string $ability
 * @property string $mark
 * @property CarbonImmutable $created_at
 */
class ApiKeyTool extends Model
{
    use BelongsToSite;

    public const UPDATED_AT = null;

    protected $table = 'ss_api_key_tools';

    protected $fillable = ['key_id', 'module', 'tool', 'title', 'ability', 'mark'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
