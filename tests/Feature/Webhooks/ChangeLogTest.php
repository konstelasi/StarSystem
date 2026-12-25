<?php

namespace Tests\Feature\Webhooks;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\Webhook;
use App\Models\WebhookCall;
use App\Net\UrlGuard;
use App\Sites\CurrentSite;
use App\Webhooks\ChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

class ChangeLogTest extends TestCase
{
    use RefreshDatabase, UsesStarDust;

    private SchemaModel $posts;

    private Webhook $webhook;

    protected function setUp(): void
    {
        parent::setUp();

        $this->posts = $this->registerModel('posts');

        foreach (['title' => 'text', 'live' => 'checkbox'] as $key => $type) {
            SchemaField::create([
                'id' => (string) Str::uuid(), 'model_id' => $this->posts->id, 'key' => $key, 'label' => Str::headline($key),
                'type' => $type, 'filterable' => $type === 'checkbox', 'position' => 1,
            ]);
        }

        $box = $this->posts->fields()->where('key', 'live')->firstOrFail();
        $this->site->update(['settings' => ['public_access' => ['models' => [['model_id' => $this->posts->id, 'published_field' => $box->id]]]]]);
        app(CurrentSite::class)->set($this->site->fresh());

        $this->webhook = Webhook::create(['name' => 'Build', 'url' => 'https://hooks.example/build', 'host' => 'hooks.example', 'secret' => 'whsec_test']);
    }

    private function entries(): EntryManager
    {
        return app(EntryManager::class);
    }

    private function write(string $title, bool $live): int
    {
        return $this->entries()->create($this->posts, ['title' => $title, 'live' => $live ? 1 : 0]);
    }

    private function change(int $id, string $title, bool $live): void
    {
        $this->entries()->update($this->posts, $id, ['title' => $title, 'live' => $live ? 1 : 0]);
    }

    /**
     * What the webhook would be told, as if the request ended here.
     *
     * @return list<array{string, bool}>
     */
    private function told(): array
    {
        app(ChangeLog::class)->flush();

        $call = WebhookCall::query()->where('webhook_id', $this->webhook->id)->first();
        $call?->delete();

        return array_map(fn (array $change) => [$change['change'], $change['public']], $call->changed ?? []);
    }

    public function test_only_what_the_public_could_see_is_told(): void
    {
        $id = $this->write('Draft', false);
        $this->change($id, 'Still a draft', false);
        $this->entries()->trash($this->posts, $this->entries()->get($this->posts, $id));
        $this->assertSame([], $this->told(), 'a draft');

        $this->entries()->restore($this->posts, $this->entries()->get($this->posts, $id));
        $this->assertSame([], $this->told(), 'a restored draft');

        $this->change($id, 'Out', true);
        $this->assertSame([['updated', true]], $this->told(), 'publishing');

        $this->change($id, 'Out again', true);
        $this->assertSame([['updated', true]], $this->told(), 'a change while public');

        $this->change($id, 'Back', false);
        $this->assertSame([['updated', false]], $this->told(), 'unpublishing');

        $this->change($id, 'Out', true);
        $this->told();
        $this->entries()->trash($this->posts, $this->entries()->get($this->posts, $id));
        $this->assertSame([['trashed', false]], $this->told(), 'trashing');

        $this->entries()->restore($this->posts, $this->entries()->get($this->posts, $id));
        $this->assertSame([['restored', true]], $this->told(), 'restoring');

        $this->entries()->trash($this->posts, $this->entries()->get($this->posts, $id));
        $this->told();
        $this->entries()->delete($this->posts, $this->entries()->get($this->posts, $id));
        $this->assertSame([], $this->told(), 'deleting from the trash');
    }

    public function test_one_request_is_one_call_sent_when_it_ends(): void
    {
        $this->app->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
        Http::fake(['*' => Http::response('', 200)]);

        $first = $this->write('One', true);
        $this->write('Two', true);
        $this->write('Unseen', false);
        $this->change($first, 'One again', true);

        Http::assertNothingSent();
        $this->app->terminate();

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($first) {
            $changes = json_decode($request->body(), true)['changes'];

            return count($changes) === 2
                && $changes[0] === ['model' => 'posts', 'entry' => $first, 'change' => 'updated', 'public' => true]
                && ! str_contains($request->body(), 'One again');
        });
    }

    public function test_another_sites_webhook_and_a_switched_off_one_hear_nothing(): void
    {
        $other = Site::create(['name' => 'Other', 'domains' => ['other.test']]);
        app(CurrentSite::class)->set($other);
        $theirs = Webhook::create(['name' => 'Theirs', 'url' => 'https://hooks.example/theirs', 'host' => 'hooks.example', 'secret' => 'whsec_other']);
        app(CurrentSite::class)->set($this->site->fresh());

        $this->write('One', true);
        app(ChangeLog::class)->flush();
        $this->assertSame(0, $theirs->calls()->count());

        WebhookCall::query()->delete();
        $this->webhook->update(['active' => false]);
        $this->write('Two', true);
        app(ChangeLog::class)->flush();
        $this->assertSame(0, WebhookCall::query()->count());
    }
}
