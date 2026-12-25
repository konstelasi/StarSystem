<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change to an entry that an app suggested. It changes nothing until a
 * person accepts it.
 *
 * Values belong to a field's id, so a renamed field still finds them. The
 * label is kept beside them for a field that is gone.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $model_id
 * @property int $entry_id
 * @property int $key_id
 * @property array<string, array{label: string, before: mixed, after: mixed}> $changes
 * @property string|null $reason
 * @property string $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable $created_at
 * @property-read ApiKey $apiKey
 */
class EntryProposal extends Model
{
    use BelongsToSite;

    public const WAITING = 'waiting';

    public const ACCEPTED = 'accepted';

    public const DISMISSED = 'dismissed';

    public const UPDATED_AT = null;

    protected $table = 'ss_entry_proposals';

    protected $fillable = ['model_id', 'entry_id', 'key_id', 'changes', 'reason', 'status', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return [
            'model_id' => 'integer',
            'entry_id' => 'integer',
            'key_id' => 'integer',
            'changes' => 'array',
            'decided_by' => 'integer',
            'decided_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ApiKey, $this>
     */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class, 'key_id');
    }

    /**
     * Removes every proposal for an entry on the current site, since they
     * hold values of it.
     */
    public static function forget(int $entryId): void
    {
        static::query()->where('entry_id', $entryId)->delete();
    }
}
