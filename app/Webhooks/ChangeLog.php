<?php

namespace App\Webhooks;

use App\Entries\EntryChange;
use App\Entries\EntryManager;
use App\Entries\EntryVersions;
use App\Entries\EntryWritten;
use App\Models\SchemaModel;
use App\Models\Webhook;
use App\Models\WebhookCall;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublishRule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use StarDust\Read\Entry;
use Throwable;

/**
 * Gathers what one request changed in public content, and leaves it for the
 * webhooks to tell when the request ends. So fifty entries published at once
 * are one call, and a save never waits for another service.
 *
 * A change counts only when the public could read the entry before or after
 * it, so nothing is said about drafts.
 */
class ChangeLog
{
    /**
     * By site, then by model and entry, so the last change of one wins.
     *
     * @var array<int, array<string, array{model: string, entry: int|null, change: string, public: bool}>>
     */
    private array $changes = [];

    /** @var array<int, true> The sites with more changes than one call names. */
    private array $more = [];

    /** @var array<int, bool> Whether a site has a webhook to tell. */
    private array $listening = [];

    private bool $registered = false;

    public function __construct(private readonly Application $app) {}

    public function note(EntryWritten $event): void
    {
        $model = $event->model;

        // A deleted entry was in the trash, out of sight already.
        if ($event->change === EntryChange::Deleted || ! $this->listening($model->tenant_id)) {
            return;
        }

        if ($this->app->make(PublicAccess::class)->forModel($model) === null) {
            return;
        }

        $entries = $this->app->make(EntryManager::class);
        $entry = $entries->get($model, $event->entryId);

        if ($entry === null) {
            return;
        }

        $rule = $this->app->make(PublishRule::class);

        $public = match ($event->change) {
            EntryChange::Created, EntryChange::Restored => $rule->isPublished($model, $entry) ? true : null,
            EntryChange::Updated => match (true) {
                $entries->isTrashed($entry) => null,
                $rule->isPublished($model, $entry) => true,
                $this->wasPublic($model, $entry) => false,
                default => null,
            },
            EntryChange::Trashed => $rule->isPublished($model, $this->outOfTrash($entry)) ? false : null,
        };

        if ($public !== null) {
            $this->add($model, $event->entryId, $event->change->value, $public);
        }
    }

    /**
     * A whole model was made public or private.
     */
    public function publicAccess(SchemaModel $model, bool $public): void
    {
        if ($this->listening($model->tenant_id)) {
            $this->add($model, null, 'public_access', $public);
        }
    }

    /**
     * Leaves what was gathered with each webhook of its site. Changes join a
     * call that is still waiting.
     *
     * @return bool Whether there was anything to leave.
     */
    public function flush(): bool
    {
        [$changes, $more] = [$this->changes, $this->more];
        $this->changes = $this->more = $this->listening = [];

        foreach ($changes as $site => $list) {
            $webhooks = Webhook::query()->withoutGlobalScope('site')->where('tenant_id', $site)->where('active', true)->pluck('id');

            foreach ($webhooks as $id) {
                $this->queue((int) $id, array_values($list), isset($more[$site]));
            }
        }

        return $changes !== [];
    }

    /**
     * @param  list<array{model: string, entry: int|null, change: string, public: bool}>  $changes
     */
    private function queue(int $webhookId, array $changes, bool $more): void
    {
        DB::transaction(function () use ($webhookId, $changes, $more) {
            // Held, so two requests ending together don't make two calls.
            if (Webhook::query()->withoutGlobalScope('site')->lockForUpdate()->find($webhookId) === null) {
                return;
            }

            $call = WebhookCall::query()->idle()->where('webhook_id', $webhookId)->orderBy('id')->first()
                ?? new WebhookCall(['webhook_id' => $webhookId, 'next_at' => now()]);

            $call->absorb($changes, $more);
            $call->save();
        });
    }

    private function add(SchemaModel $model, ?int $entryId, string $change, bool $public): void
    {
        $site = $model->tenant_id;
        $key = "{$model->slug}:{$entryId}";

        if (! isset($this->changes[$site][$key]) && count($this->changes[$site] ?? []) >= WebhookCall::MOST_CHANGES) {
            $this->more[$site] = true;

            return;
        }

        $this->changes[$site][$key] = ['model' => $model->slug, 'entry' => $entryId, 'change' => $change, 'public' => $public];
        $this->sendAtTheEnd();
    }

    /**
     * After the answer has gone out, where the host allows that.
     */
    private function sendAtTheEnd(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;
        $this->app->terminating(fn () => $this->tell());
    }

    /**
     * Never lets a webhook fail what was saved.
     */
    private function tell(): void
    {
        if ($this->changes === []) {
            $this->listening = [];

            return;
        }

        // Carry on if the person has left the page.
        ignore_user_abort(true);

        try {
            if ($this->flush()) {
                $this->app->make(WebhookSender::class)->sendDue(5);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Looked up once, so a site without webhooks pays one query per request.
     */
    private function listening(int $site): bool
    {
        return $this->listening[$site] ??= Webhook::query()->withoutGlobalScope('site')->where('tenant_id', $site)->where('active', true)->exists();
    }

    /**
     * Whether the entry as it was before this save could be read by anyone.
     */
    private function wasPublic(SchemaModel $model, Entry $entry): bool
    {
        $entries = $this->app->make(EntryManager::class);
        $before = $this->app->make(EntryVersions::class)->find($model, $entry->id, $entries->version($entry) - 1);

        return $before !== null && $this->app->make(PublishRule::class)->wasPublished($model, $before);
    }

    private function outOfTrash(Entry $entry): Entry
    {
        return new Entry($entry->id, $entry->tenantId, $entry->modelId, [...$entry->fields, EntryManager::TRASH_FIELD => 0], $entry->createdAt, $entry->deletedAt);
    }
}
