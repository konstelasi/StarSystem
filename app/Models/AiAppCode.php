<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-time code an AI app trades for the secret of a key, with what the
 * person chose for it. Make and trade them through App\AiApps\SignIn\ConnectCodes.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $code_hash
 * @property int $user_id
 * @property string $app_id
 * @property string $app_name
 * @property string $redirect_uri
 * @property string $resource
 * @property string $challenge
 * @property array{files: list<string>, models: array<int, list<string>>, tools?: array<string, string>} $permissions
 * @property string $key_name
 * @property CarbonImmutable $key_expires_at
 * @property int|null $renews_key_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property int|null $secret_id
 * @property-read User|null $person
 */
class AiAppCode extends Model
{
    use BelongsToSite;

    protected $table = 'ss_ai_app_codes';

    protected $fillable = [
        'code_hash', 'user_id', 'app_id', 'app_name', 'redirect_uri', 'resource', 'challenge',
        'permissions', 'key_name', 'key_expires_at', 'renews_key_id', 'expires_at', 'used_at', 'secret_id',
    ];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'key_expires_at' => 'datetime',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
