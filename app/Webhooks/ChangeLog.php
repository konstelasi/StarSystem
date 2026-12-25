<?php

namespace App\Webhooks;

use App\Entries\EntryChange;
use App\Entries\EntryManager;
use App\Entries\EntryVersions;
use App\Entries\EntryWritten;
use App\Files\File;
use App\Files\FileUses;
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

    /**
     * Changes of a model's fields, by site and model. Each waits until the
     * fields are rewritten.
     *
     * @var array<int, array<int, array{model: string, entry: null, change: string, public: bool}>>
     */
    private array $held = [];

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
     * A public model was renamed, or its fields changed. The call waits until
     * that is finished.
     */
    public function schema(SchemaModel $model): void
    {
        if ($this->listening($model->tenant_id)) {
            $this->held[$model->tenant_id][$model->id] = ['model' => $model->slug, 'entry' => null, 'change' => 'updated', 'public' => true];
            $this->sendAtTheEnd();
        }
    }

    /**
     * A file was renamed, described, thrown away or brought back, which shows
     * in every published entry that holds it.
     */
    public function file(File $file): void
    {
        $site = $file->tenant_id;

        if (! $this->listening($site)) {
            return;
        }

        $uses = $this->app->make(FileUses::class)->holding($file);
        $models = SchemaModel::query()->with('fields')->where('status', SchemaModel::ACTIVE)->whereIn('id', array_keys($uses))->get();

        foreach ($models as $model) {
            if ($this->app->make(PublicAccess::class)->forModel($model) === null) {
                continue;
            }

            foreach (array_chunk($uses[$model->id], WebhookCall::MOST_CHANGES) as $ids) {
                foreach ($this->app->make(EntryManager::class)->getMany($model, $ids) as $entry) {
                    if ($this->app->make(PublishRule::class)->isPublished($model, $entry)) {
                        $this->add($model, $entry->id, EntryChange::Updated->value, true);
                    }
                }

                // Enough to say there are more.
                if (isset($this->more[$site])) {
                    break;
                }
            }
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
        [$changes, $more, $held] = [$this->changes, $this->more, $this->held];
        $this->changes = $this->more = $this->held = $this->listening = [];

        foreach ($changes as $site => $list) {
            foreach ($this->webhooks($site) as $id) {
                $this->queue($id, array_values($list), isset($more[$site]));
            }
        }

        foreach ($held as $site => $models) {
            foreach ($this->webhooks($site) as $id) {
                foreach ($models as $model => $change) {
                    $this->queue($id, [$change], false, $model);
                }
            }
        }

        return $changes !== [] || $held !== [];
    }

    /**
     * @return list<int>
     */
    private function webhooks(int $site): array
    {
        return array_values(Webhook::query()->withoutGlobalScope('site')->where('tenant_id', $site)->where('active', true)->get(['id'])->map(fn (Webhook $webhook) => $webhook->id)->all());
    }

    /**
     * @param  list<array{model: string, entry: int|null, change: string, public: bool}>  $changes
     * @param  int|null  $waitsFor  A model that has to finish changing first. Its call is kept apart, so nothing else waits.
     */
    private function queue(int $webhookId, array $changes, bool $more, ?int $waitsFor = null): void
    {
        DB::transaction(function () use ($webhookId, $changes, $more, $waitsFor) {
            // Held, so two requests ending together don't make two calls.
            if (Webhook::query()->withoutGlobalScope('site')->lockForUpdate()->find($webhookId) === null) {
                return;
            }

            $call = WebhookCall::query()->idle()->where('webhook_id', $webhookId)->where('waits_for', $waitsFor)->orderBy('id')->first()
                ?? new WebhookCall(['webhook_id' => $webhookId, 'next_at' => now(), 'waits_for' => $waitsFor]);

            // The newest name of a held model is the one to tell.
            if ($waitsFor !== null) {
                $call->changed = [];
            }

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
        if ($this->changes === [] && $this->held === []) {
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
