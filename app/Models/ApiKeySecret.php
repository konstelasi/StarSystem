<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One secret of a key. Only its sha256 is stored, so a leaked row is not a
 * working key. It has no site of its own. Reading its key goes through the
 * site scope, so on another site that key is null.
 *
 * @property int $id
 * @property int $api_key_id
 * @property string $public_id
 * @property string $hash
 * @property string $last_four
 * @property int|null $issued_to
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ApiKey|null $key
 */
class ApiKeySecret extends Model
{
    protected $table = 'ss_api_key_secrets';

    protected $fillable = ['public_id', 'hash', 'last_four', 'issued_to', 'expires_at'];

    protected $hidden = ['hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ApiKey, $this>
     */
    public function key(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class, 'api_key_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_to');
    }

    /**
     * Whether it hasn't been replaced, or was and still works for a while.
     */
    public function isLive(): bool
    {
        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}
