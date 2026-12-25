<?php

namespace Tests\Feature\Webhooks;

use App\Entries\EntryManager;
use App\Files\FileStore;
use App\Models\SchemaModel;
use App\Models\Webhook;
use App\Models\WebhookCall;
use App\Net\UrlGuard;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Sites\CurrentSite;
use App\Webhooks\ChangeLog;
use App\Webhooks\WebhookSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Changes to public output that no entry is saved for.
 */
class SchemaAndFileChangesTest extends TestCase
{
    use FakeUploads, ManagesTestModels, RefreshDatabase, UsesStarDust;

    private SchemaModel $posts;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('files');
        $this->posts = $this->create('posts', 'Posts');
        $this->site->update(['settings' => ['public_access' => ['models' => [['model_id' => $this->posts->id, 'published_field' => null]]]]]);
        app(CurrentSite::class)->set($this->site->fresh());

        $this->app->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
        Http::fake(['*' => Http::response('', 200)]);
    }

    private function webhook(): void
    {
        // What was written before there was anyone to tell, as an earlier request would.
        app(ChangeLog::class)->flush();

        Webhook::create(['name' => 'Build', 'url' => 'https://hooks.example/build', 'host' => 'hooks.example', 'secret' => 'whsec_test']);
    }

    private function renamed(string $from, string $to): ModelSchema
    {
        $model = $this->posts->refresh();

        return new ModelSchema($model->slug, $model->label, fields: $model->fields->map(fn ($field) => new FieldSpec(
            $field->id, $field->key === $from ? $to : $field->key, $field->label, $field->type,
        ))->all());
    }

    private function send(): void
    {
        app(ChangeLog::class)->flush();
        app(WebhookSender::class)->sendDue(5);
    }

    public function test_a_renamed_field_is_told_once_it_is_rewritten(): void
    {
        app(EntryManager::class)->create($this->posts, ['title' => 'One', 'body' => 'Text']);
        $this->drain();
        $this->webhook();

        $this->assertTrue($this->manager()->save($this->posts, $this->renamed('body', 'story'))->succeeded());
        $this->send();

        Http::assertNothingSent();
        $this->assertSame(0, WebhookCall::query()->sole()->attempts);

        $this->drain();
        $this->travel(2)->minutes();
        $this->send();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => json_decode($request->body(), true)['changes'] === [['model' => 'posts', 'entry' => null, 'change' => 'updated', 'public' => true]]);
        $this->assertSame(0, WebhookCall::query()->count());
    }

    public function test_a_file_a_public_entry_holds_is_told_as_that_entry(): void
    {
        $store = app(FileStore::class);
        $held = $store->store($this->png());
        $unused = $store->store($this->pdf());
        $entry = app(EntryManager::class)->create($this->posts, ['title' => $held->uuid, 'body' => '']);
        $this->webhook();

        $store->describe($unused, 'Nobody sees this');
        $store->move($held, '2026');
        $this->send();
        Http::assertNothingSent();

        $told = [['model' => 'posts', 'entry' => $entry, 'change' => 'updated', 'public' => true]];

        foreach ([fn () => $store->describe($held, 'Bread'), fn () => $store->delete($held), fn () => $held->restore()] as $i => $change) {
            $change();
            $this->send();

            Http::assertSentCount($i + 1);
            $this->assertSame($told, json_decode(Http::recorded()->last()[0]->body(), true)['changes']);
        }
    }
}
