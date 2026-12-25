<?php

namespace App\Models;

use App\Access\Grants;
use App\Access\KeyAbility;
use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A key an outside program uses on one site. It acts as an account of its
 * own, which can't sign in, and its permissions sit in a role row that only
 * it uses. Make and change keys through App\Api\ApiKeys.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $user_id
 * @property int $role_id
 * @property string $name
 * @property string|null $ai_app_id
 * @property string|null $ai_app_name
 * @property CarbonImmutable|null $ai_app_connected_at
 * @property int|null $created_by
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ApiKey extends Model
{
    use BelongsToSite;

    protected $table = 'ss_api_keys';

    protected $fillable = ['user_id', 'role_id', 'name', 'created_by', 'expires_at', 'revoked_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'ai_app_connected_at' => 'datetime',
        ];
    }

    /**
     * The account the key acts as, which is the author of what it writes.
     *
     * @return BelongsTo<User, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<ApiKeySecret, $this>
     */
    public function secrets(): HasMany
    {
        return $this->hasMany(ApiKeySecret::class)->orderByDesc('id');
    }

    /**
     * The keys that are neither revoked nor expired.
     *
     * @param  Builder<ApiKey>  $query
     * @return Builder<ApiKey>
     */
    public function scopeWorking(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * What the key may do. Nothing once it is revoked or expired, and never
     * more than a key can hold, whatever its rows say.
     */
    public function grants(): Grants
    {
        if ($this->isRevoked() || $this->isExpired()) {
            return new Grants;
        }

        return new Grants(
            array_values(array_intersect($this->role->abilities(), array_keys(KeyAbility::files()))),
            array_map(
                fn (array $abilities) => KeyAbility::withImplied(array_values(array_intersect($abilities, array_keys(KeyAbility::entries())))),
                $this->role->modelAbilities(),
            ),
        );
    }
}
