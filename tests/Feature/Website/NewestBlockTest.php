<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Files\File;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Frontend\Blocks\NewestEntries;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\OldAddresses;
use Modules\Frontend\PresentedBlock;
use Modules\Frontend\PresentedEntry;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * One scenario, because a StarDust test costs set-up and a drain however
 * small.
 */
class NewestBlockTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_the_newest_published_entries_of_a_list_are_shown()
    {
        config(['starsystem.multisite' => true]);

        $pages = $this->model('pages', new FieldSpec((string) Str::uuid(), 'content', 'Content', 'blocks'));
        $news = $this->model(
            'news',
            new FieldSpec((string) Str::uuid(), 'photo', 'Photo', 'file'),
            new FieldSpec((string) Str::uuid(), 'content', 'Content', 'blocks'),
        );
        $secret = $this->model('secret');
        $entries = app(EntryManager::class);

        $newest = fn (string $id, array $data) => ['id' => $id, 'type' => 'frontend.newest', 'data' => $data];
        $photo = File::create(['folder' => '', 'original_name' => 'bread.jpg', 'path' => 'tests/bread.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'sha256' => hash('sha256', 'bread')]);

        foreach (range(1, 4) as $n) {
            $entries->create($news, ['slug' => "bread-{$n}", 'title' => "Bread {$n}", 'published' => 1]);
        }

        $entries->create($news, ['slug' => 'bread-5', 'title' => 'Bread 5', 'published' => 1, 'photo' => $photo->uuid, 'content' => [
            ['id' => 'ffffffff', 'type' => 'text', 'data' => ['body' => '<p>Still warm.</p>']],
            ['id' => 'hhhhhhhh', 'type' => 'text', 'data' => ['body' => '<p>Marzipan week.</p>'], 'hidden' => true],
            $newest('gggggggg', ['list' => 'news']),
        ]]);
        $entries->create($news, ['slug' => 'unbaked', 'title' => 'Unbaked draft', 'published' => 0]);
        // Written before the list had an address, so it has no page.
        $entries->create($news, ['slug' => 'Not A Page', 'title' => 'No address', 'published' => 1]);
        $entries->create($secret, ['slug' => 'plan', 'title' => 'Secret recipe', 'published' => 1]);

        $entries->create($pages, ['slug' => 'home', 'title' => 'Welcome', 'published' => 1, 'content' => [
            $newest('aaaaaaaa', ['title' => 'Latest news', 'list' => '/news']),
            $newest('bbbbbbbb', ['title' => 'One more look', 'list' => 'news', 'count' => 1]),
            $newest('cccccccc', ['title' => 'Nowhere', 'list' => 'nowhere']),
            $newest('dddddddd', ['title' => 'Not for visitors', 'list' => 'secret']),
            ['id' => 'eeeeeeee', 'type' => 'text', 'data' => ['body' => '<p>We bake at six.</p>']],
        ]]);
        $this->drain();

        $published = fn (SchemaModel $model) => ['published_field' => $this->field($model, 'published')];
        $rows = [
            $this->row($pages, ['path' => '', 'home_slug' => 'home', 'label' => 'Pages', ...$published($pages)]),
            $this->row($news, ['path' => 'news', 'list' => true, 'label' => 'News', ...$published($news)]),
        ];
        // The model at "secret" has an address and is not public.
        $rows[] = $this->row($secret, ['path' => 'secret', 'list' => true, 'label' => 'Secret']);
        $this->site->update(['settings' => [
            'frontend' => ['routes' => $rows],
            'public_access' => ['models' => array_slice($rows, 0, 2)],
        ]]);

        $html = $this->get('http://'.$this->site->domains[0])->assertOk()->getContent();

        $this->assertStringContainsString('<h2>Latest news</h2>', $html);
        $this->assertStringContainsString('<div id="block-aaaaaaaa" class="block block--frontend-newest">', $html);
        // Three when nothing is said, newest first, and one where one is asked for.
        $this->assertSame([2, 1, 1, 0, 0], array_map(fn (int $n) => substr_count($html, ">Bread {$n}</a>"), [5, 4, 3, 2, 1]));
        $this->assertStringNotContainsString('Unbaked draft', $html);
        $this->assertStringNotContainsString('No address', $html);
        $this->assertStringNotContainsString('Secret recipe', $html);
        $this->assertStringNotContainsString('Nowhere', $html);
        $this->assertStringNotContainsString('Not for visitors', $html);
        $this->assertStringContainsString('<meta name="description" content="We bake at six.">', $html);

        $markdown = $this->get('http://'.$this->site->domains[0].'/index.md')->assertOk()->getContent();

        $this->assertStringContainsString('## One more look', $markdown);
        $this->assertStringContainsString('[Bread 5](http://'.$this->site->domains[0].'/news/bread-5.md)', $markdown);
        // A block hidden in a listed entry stays away from the list that shows it.
        $list = $this->get('http://'.$this->site->domains[0].'/news')->assertOk()->getContent();
        $llms = $this->get('http://'.$this->site->domains[0].'/llms.txt')->assertOk()->getContent();

        foreach ([$html, $markdown, $list, $llms] as $given) {
            $this->assertStringNotContainsString('Marzipan', $given);
        }

        $this->assertStringContainsString('>Bread 5</a>', $list);
        $this->assertStringNotContainsString('Which list', $markdown);
        $this->assertStringNotContainsString('Nowhere', $markdown);

        // The list may be written as a person would, or pasted from the browser.
        app(CurrentSite::class)->set($this->site);
        $titles = function (string $address): array {
            app(NewestEntries::class)->forget();

            return array_map(fn (PresentedEntry $item) => $item->title, app(NewestEntries::class)->of($address, 2));
        };
        $this->assertSame(['Bread 5', 'Bread 4'], $titles('News'));
        $this->assertSame(['Bread 5', 'Bread 4'], $titles('https://'.$this->site->domains[0].'/news/?from=menu'));
        $this->assertSame([], $titles('Latest news'));

        // A theme gets each entry as on the list's own page.
        app(NewestEntries::class)->forget();
        $latest = app(NewestEntries::class)->of('news', 1)[0];
        $this->assertStringContainsString($photo->uuid, (string) $latest->picture()?->url);
        $this->assertStringContainsString($photo->uuid, (string) $latest->file('photo')?->url);
        // A list inside a listed entry is left out, so two lists never draw each other without end.
        $this->assertSame(['text'], array_map(fn (PresentedBlock $block) => $block->type, $latest->blocks('content')));

        // The Website page gives both lists other addresses, and the blocks still name the old ones.
        $moved = [$rows[0], [...$rows[1], 'path' => 'berita'], [...$rows[2], 'path' => 'resep']];
        $this->site->update(['settings' => [
            'frontend' => ['routes' => $moved],
            'public_access' => ['models' => array_slice($rows, 0, 2)],
        ]]);
        app(OldAddresses::class)->noteRoutes($rows, $moved);

        $html = $this->get('http://'.$this->site->domains[0])->assertOk()->getContent();

        $this->assertStringContainsString('/berita/bread-5">Bread 5</a>', $html);
        $this->assertStringNotContainsString('Secret recipe', $html);
    }

    private function model(string $slug, FieldSpec ...$more): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            ...$more,
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function row(SchemaModel $model, array $changes): array
    {
        return [
            ...(new FrontendRoute($model->id, '', $this->field($model, 'slug'), $this->field($model, 'title'), false, null, $model->label))->toArray(),
            ...$changes,
        ];
    }

    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;
    }
}
