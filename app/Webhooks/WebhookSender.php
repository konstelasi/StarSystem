<?php

namespace App\Webhooks;

use App\Models\SchemaChange;
use App\Models\SchemaModel;
use App\Models\Webhook;
use App\Models\WebhookCall;
use App\Net\FetchRefused;
use App\Net\PinnedPost;
use App\Sites\CurrentSite;
use App\Sites\SiteLinks;
use App\StarDust\StarDustService;
use App\StarDust\TickPause;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Calls the addresses that are waiting to hear. A call that fails is tried
 * again after a longer wait each time and dropped after the last try.
 */
class WebhookSender
{
    /** How long one call may take, in seconds. */
    private const SECONDS = 5;

    /** Minutes to wait after each failed try. A try after the last wait ends it. */
    private const WAITS = [1, 5, 30, 120, 720];

    public const TRIES = 6;

    public function __construct(
        private readonly PinnedPost $post,
        private readonly TickPause $pause,
    ) {}

    /**
     * Sends the calls that are due, on every site, for about $seconds. Those
     * never tried go first, so a dead address can't hold up the others.
     */
    public function sendDue(int $seconds): void
    {
        // An update is swapping files and tables.
        if ($this->pause->active()) {
            return;
        }

        $until = microtime(true) + $seconds;
        $seen = [];

        while (($left = $until - microtime(true)) >= 1) {
            $call = WebhookCall::query()->idle()->where('next_at', '<=', now())->whereNotIn('id', $seen)
                ->orderBy('attempts')->orderBy('next_at')->orderBy('id')->first();

            if ($call === null) {
                return;
            }

            $seen[] = $call->id;
            $this->send($call, min(self::SECONDS, (int) ceil($left)));
        }
    }

    /**
     * One call with a made-up change, so someone can see whether the address
     * answers. When it does, the calls still waiting for it are sent at once.
     *
     * @return array{status: int|null, error: string|null}
     */
    public function test(Webhook $webhook): array
    {
        $result = $this->post($webhook, [['model' => null, 'entry' => null, 'change' => 'test', 'public' => false]], false, self::SECONDS);

        $webhook->update($this->outcome($result) + ['given_up' => false]);

        if ($result['error'] === null) {
            WebhookCall::query()->idle()->where('webhook_id', $webhook->id)->update(['next_at' => now()]);
            $this->sendDue(self::SECONDS);
        }

        return $result;
    }

    private function send(WebhookCall $call, int $seconds): void
    {
        // One call to an address at a time.
        $lock = Cache::lock("webhook:{$call->webhook_id}", 30);

        if (! $lock->get()) {
            return;
        }

        try {
            // Not a try, so the look again costs none.
            if ($call->waits_for !== null && ! $this->finished($call)) {
                WebhookCall::query()->whereKey($call->id)->update(['next_at' => now()->addMinute()]);

                return;
            }

            $claimed = $this->claim($call->id);

            if ($claimed === null) {
                return;
            }

            [$call, $webhook, $due] = $claimed;
            $started = microtime(true);
            $result = $this->post($webhook, $call->changed, $call->more, $seconds);

            // Cut short by this run's own time limit, which says nothing
            // about the service, so it isn't a try.
            if ($result['status'] === null && $seconds < self::SECONDS && microtime(true) - $started >= $seconds - 0.5) {
                WebhookCall::query()->whereKey($call->id)->update(['attempts' => $call->attempts - 1, 'next_at' => $due, 'sending_until' => null]);

                return;
            }

            $this->settle($call->id, $webhook->id, $result);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether the model a call waits for is done changing: no unfinished save,
     * and no field still being renamed or retyped in the background.
     */
    private function finished(WebhookCall $call): bool
    {
        $webhook = Webhook::query()->withoutGlobalScope('site')->find($call->webhook_id);

        if ($webhook === null) {
            return true;
        }

        $current = app(CurrentSite::class);
        $before = $current->has() ? $current->get() : null;
        $current->set($webhook->site()->firstOrFail());

        try {
            $model = SchemaModel::query()->find($call->waits_for);

            if ($model === null || $model->isDeleting()) {
                return true;
            }

            return ! SchemaChange::query()->where('model_id', $model->id)->whereIn('status', SchemaChange::UNFINISHED)->exists()
                && ! collect(app(StarDustService::class)->fieldStates($model->stardust_model_id))
                    ->contains(fn (array $field) => in_array($field['state'], ['renaming', 'retyping'], true));
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            $before === null ? $current->forget() : $current->set($before);
        }
    }

    /**
     * Marks the call as on its way and counts the try before it is made, so a
     * process that dies here still leaves a call that waits and gives up.
     *
     * @return array{WebhookCall, Webhook, CarbonImmutable}|null
     */
    private function claim(int $id): ?array
    {
        return DB::transaction(function () use ($id): ?array {
            $call = WebhookCall::query()->find($id);
            $webhook = $call === null ? null : $this->lock($call->webhook_id);
            // Read again under the lock, since changes may just have joined it.
            $call = $webhook === null ? null : WebhookCall::query()->idle()->where('next_at', '<=', now())->lockForUpdate()->find($id);

            if ($call === null) {
                return null;
            }

            if (! $webhook->active || $call->attempts >= self::TRIES) {
                $call->delete();

                return null;
            }

            $due = $call->next_at;
            $call->update([
                'attempts' => $call->attempts + 1,
                'next_at' => now()->addMinutes(self::WAITS[$call->attempts] ?? 0),
                'sending_until' => now()->addMinute(),
                'waits_for' => null,
            ]);

            return [$call, $webhook, $due];
        });
    }

    /**
     * @param  array{status: int|null, error: string|null}  $result
     */
    private function settle(int $id, int $webhookId, array $result): void
    {
        DB::transaction(function () use ($id, $webhookId, $result) {
            $webhook = $this->lock($webhookId);
            $call = $webhook === null ? null : WebhookCall::query()->find($id);

            // Deleted or switched off while the call was on its way.
            if ($webhook === null || $call === null) {
                return;
            }

            $gaveUp = $result['error'] !== null && $call->attempts >= self::TRIES;
            $webhook->update($this->outcome($result) + ['given_up' => $gaveUp]);

            if ($result['error'] === null || $gaveUp) {
                $call->delete();

                return;
            }

            // What changed in the meantime waits with it, so an address that is
            // down never has more than one call waiting.
            foreach (WebhookCall::query()->idle()->where('webhook_id', $webhookId)->whereNull('waits_for')->whereKeyNot($id)->orderBy('id')->get() as $newer) {
                $call->absorb($newer->changed, $newer->more);
                $newer->delete();
            }

            $call->sending_until = null;
            $call->save();
        });
    }

    /**
     * The webhook of any site, held until the transaction ends.
     */
    private function lock(int $id): ?Webhook
    {
        return Webhook::query()->withoutGlobalScope('site')->lockForUpdate()->find($id);
    }

    /**
     * @param  array{status: int|null, error: string|null}  $result
     * @return array<string, mixed>
     */
    private function outcome(array $result): array
    {
        return [
            'last_called_at' => now(),
            'last_status' => $result['status'],
            'last_error' => $result['error'] === null ? null : mb_substr($result['error'], 0, 190),
        ];
    }

    /**
     * The body names what changed and holds no values, so a wrong address
     * never leaks a text.
     *
     * @param  list<array{model: string|null, entry: int|null, change: string, public: bool}>  $changes
     * @return array{status: int|null, error: string|null} The error is null when the call got through.
     */
    private function post(Webhook $webhook, array $changes, bool $more, int $seconds): array
    {
        $current = new CurrentSite;
        $current->set($webhook->site()->firstOrFail());

        $body = json_encode([
            'event' => 'content.changed',
            'site' => (new SiteLinks($current))->root(),
            'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'changes' => array_map(fn (array $change) => [
                'model' => $change['model'],
                'entry' => $change['entry'],
                'change' => $change['change'],
                'public' => $change['public'],
            ], $changes),
            'more' => $more,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        try {
            $status = $this->post->send($webhook->url, $body, [
                'X-StarSystem-Event' => 'content.changed',
                'X-StarSystem-Signature' => Signature::header($body, $webhook->secret, now()->getTimestamp()),
            ], $seconds);
        } catch (FetchRefused $e) {
            return ['status' => null, 'error' => $e->getMessage()];
        } catch (DecryptException $e) {
            report($e);

            return ['status' => null, 'error' => 'Its saved address can\'t be read any more. Delete it and add it again.'];
        }

        return ['status' => $status, 'error' => match (true) {
            $status >= 200 && $status < 300 => null,
            $status >= 300 && $status < 400 => "It answered {$status}, which sends the call elsewhere. That is not followed.",
            default => "It answered {$status}.",
        }];
    }
}
