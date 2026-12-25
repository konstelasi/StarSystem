<?php

namespace Tests\Concerns;

use App\Access\SiteAccess;
use App\Api\ApiKeys;
use App\Entries\EntryManager;
use App\Files\File;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\OptionsSource;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * A small bakery for tests of the content API: public Posts with a published
 * box, public Authors where everything is public, and private Orders. Needs
 * UsesStarDust.
 */
trait MakesApiContent
{
    protected SchemaModel $authors;

    protected SchemaModel $posts;

    protected SchemaModel $orders;

    /**
     * StarDust commits on its own connection, so the promotions a test
     * queues outlive its rollback. Finishing them keeps later ticks idle.
     */
    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    protected function openBakery(): void
    {
        config(['starsystem.multisite' => true]);

        $this->authors = $this->contentModel('authors', [
            new FieldSpec((string) Str::uuid(), 'name', 'Name', 'text', filterable: true),
        ]);
        $this->orders = $this->contentModel('orders', [
            new FieldSpec((string) Str::uuid(), 'buyer', 'Buyer', 'text'),
        ]);
        $this->posts = $this->contentModel('posts', [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', helper: 'Shown at the top of the page.', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
            new FieldSpec((string) Str::uuid(), 'event_day', 'Event day', 'datetime', ['date_only' => true], filterable: true),
            new FieldSpec((string) Str::uuid(), 'starts_at', 'Starts at', 'datetime', filterable: true),
            new FieldSpec((string) Str::uuid(), 'price', 'Price', 'number', filterable: true),
            new FieldSpec((string) Str::uuid(), 'tags', 'Tags', 'checkboxes', ['options' => OptionsSource::static([
                ['value' => 'bread', 'label' => 'Bread'], ['value' => 'news', 'label' => 'News'],
            ])]),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'author', 'Author', 'relation', ['target' => ['model' => $this->authors->id, 'label_field' => $this->fieldId($this->authors, 'name')]]),
            new FieldSpec((string) Str::uuid(), 'order', 'Order', 'relation', ['target' => ['model' => $this->orders->id, 'label_field' => $this->fieldId($this->orders, 'buyer')]]),
            new FieldSpec((string) Str::uuid(), 'cover', 'Cover', 'file'),
        ]);
        $this->drain();

        app(PublicAccess::class)->put(new PublicModel($this->posts->id, $this->fieldId($this->posts, 'published')));
        app(PublicAccess::class)->put(new PublicModel($this->authors->id, null));
    }

    /**
     * @param  list<FieldSpec>  $fields
     */
    protected function contentModel(string $slug, array $fields): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: $fields));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }

    protected function fieldId(SchemaModel $model, string $key): string
    {
        return (string) $model->fields()->where('key', $key)->value('id');
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected function add(SchemaModel $model, array $fields): int
    {
        return app(EntryManager::class)->create($model, $fields);
    }

    protected function photo(): File
    {
        return File::create([
            'folder' => '2026/shop', 'original_name' => 'oven.jpg', 'path' => '1/2026/12/oven.jpg', 'mime' => 'image/jpeg',
            'size' => 182044, 'sha256' => str_repeat('a', 64), 'width' => 1600, 'height' => 1067, 'alt' => 'Bread in a stone oven',
        ]);
    }

    /**
     * @param  array<int, list<string>>  $models  Abilities by model id.
     * @param  list<string>  $files
     */
    protected function keyFor(array $models, array $files = []): string
    {
        $maker = User::factory()->create();
        SiteUser::query()->where('user_id', $maker->id)->update(['role_id' => Role::builtIn(Role::ADMINISTRATOR)->id]);
        app(SiteAccess::class)->forget();

        return app(ApiKeys::class)->create($maker, 'Shop '.Str::random(6), $files, $models)['token'];
    }

    /**
     * Sends a request the way an app does, with nothing else in it.
     *
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    protected function api(string $method, string $address, ?array $body = null, ?string $key = null, array $headers = []): TestResponse
    {
        $server = $body === null ? [] : ['CONTENT_TYPE' => 'application/json'];
        $headers += $key === null ? [] : ['Authorization' => "Bearer {$key}"];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(strtr($name, '-', '_'))] = $value;
        }

        return $this->call($method, "http://{$this->site->domains[0]}/api/v1/{$address}", server: $server, content: $body === null ? null : (string) json_encode($body));
    }
}
