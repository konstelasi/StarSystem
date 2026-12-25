<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A call that has not got through yet. It has no site of its own, so reach it
 * through a webhook.
 *
 * @property int $id
 * @property int $webhook_id
 * @property list<array{model: string|null, entry: int|null, change: string, public: bool}> $changed What the call will name, not Eloquent's own $changes.
 * @property bool $more Some changes were left out.
 * @property int $attempts
 * @property CarbonImmutable $next_at
 * @property CarbonImmutable|null $sending_until
 * @property int|null $waits_for The model that has to finish changing first.
 */
class WebhookCall extends Model
{
    public const UPDATED_AT = null;

    /** The most changes one call names. */
    public const MOST_CHANGES = 100;

    protected $table = 'ss_webhook_calls';

    protected $fillable = ['webhook_id', 'changed', 'more', 'attempts', 'next_at', 'sending_until', 'waits_for'];

    protected $attributes = ['more' => false, 'attempts' => 0];

    protected function casts(): array
    {
        return [
            'webhook_id' => 'integer',
            'changed' => 'array',
            'more' => 'boolean',
            'attempts' => 'integer',
            'waits_for' => 'integer',
            'next_at' => 'datetime',
            'sending_until' => 'datetime',
        ];
    }

    /**
     * The calls that are not on their way right now.
     *
     * @param  Builder<WebhookCall>  $query
     * @return Builder<WebhookCall>
     */
    public function scopeIdle(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('sending_until')->orWhere('sending_until', '<', now()));
    }

    /**
     * Adds changes to what the call says. A change of the same entry replaces
     * the one before it. News does not sit out the long wait an earlier failure
     * set, so a call that was waiting is tried soon and a few more times.
     *
     * @param  list<array{model: string|null, entry: int|null, change: string, public: bool}>  $changes
     */
    public function absorb(array $changes, bool $more): void
    {
        $all = [];

        foreach ([...($this->changed ?? []), ...$changes] as $change) {
            // Named again, since MySQL reorders the keys of stored JSON.
            $all["{$change['model']}:{$change['entry']}"] = [
                'model' => $change['model'],
                'entry' => $change['entry'],
                'change' => $change['change'],
                'public' => $change['public'],
            ];
        }

        $this->changed = array_values(array_slice($all, 0, self::MOST_CHANGES));
        $this->more = $this->more || $more || count($all) > self::MOST_CHANGES;

        if ($this->exists && $changes !== []) {
            $this->attempts = min($this->attempts, 3);
            $this->next_at = $this->next_at->min(now()->addMinutes(5));
        }
    }
}
