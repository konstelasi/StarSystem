<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * An address of another service that is called when the site's public content
 * changes.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string $url
 * @property string $host
 * @property string $secret
 * @property bool $active
 * @property CarbonImmutable|null $last_called_at
 * @property int|null $last_status
 * @property string|null $last_error
 * @property bool $given_up
 */
class Webhook extends Model
{
    use BelongsToSite;

    /** How many one site may have. */
    public const MOST = 5;

    protected $table = 'ss_webhooks';

    protected $fillable = ['name', 'url', 'host', 'secret', 'active', 'last_called_at', 'last_status', 'last_error', 'given_up'];

    protected $hidden = ['url', 'secret'];

    protected $attributes = ['active' => true, 'given_up' => false];

    protected function casts(): array
    {
        return [
            'url' => 'encrypted',
            'secret' => 'encrypted',
            'active' => 'boolean',
            'given_up' => 'boolean',
            'last_called_at' => 'datetime',
            'last_status' => 'integer',
        ];
    }

    public static function newSecret(): string
    {
        return 'whsec_'.Str::random(32);
    }

    /**
     * @return HasMany<WebhookCall, $this>
     */
    public function calls(): HasMany
    {
        return $this->hasMany(WebhookCall::class);
    }
}
