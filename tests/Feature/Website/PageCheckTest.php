<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Files\File;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Frontend\PageCheck;
use RuntimeException;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * What the form of an entry says a visitor would trip over on its page.
 */
class PageCheckTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private SchemaModel $pages;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->loadWebsiteModule();
        Http::preventStrayRequests();

        $this->pages = app(SchemaManager::class)->createModel(new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
            new FieldSpec((string) Str::uuid(), 'link', 'Link', 'url', settings: ['own_site' => true]),
            new FieldSpec((string) Str::uuid(), 'photo', 'Photo', 'file'),
            new FieldSpec((string) Str::uuid(), 'content', 'Content', 'blocks'),
        ]))->model;

        $field = fn (string $key) => SchemaField::query()->where('model_id', $this->pages->id)->where('key', $key)->sole()->id;
        $row = [
            'model_id' => $this->pages->id, 'path' => '', 'slug_field' => $field('slug'), 'title_field' => $field('title'),
            'published_field' => $field('published'), 'list' => false, 'home_slug' => 'home', 'label' => 'Pages',
        ];
        $this->site->update(['settings' => [
            'frontend' => ['routes' => [$row], 'old_addresses' => []],
            'public_access' => ['models' => [$row]],
        ]]);

        $this->actingAs(User::factory()->installOwner()->create());
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_links_that_lead_nowhere_are_named()
    {
        $entries = app(EntryManager::class);
        $entries->create($this->pages, ['slug' => 'home', 'title' => 'Home', 'published' => 1]);
        $entries->create($this->pages, ['slug' => 'about', 'title' => 'About', 'published' => 1]);
        $entries->create($this->pages, ['slug' => 'secret', 'title' => 'Secret', 'published' => 0]);
        $file = $this->file('menu.pdf', 'application/pdf');
        $this->drain();

        $domain = $this->site->domains[0];
        $good = [
            '/', '/about', '/About?from=home#hours', 'about', './about.md', '/login', '/admin', '#hours', '?page=2',
            "/files/{$file->uuid}/menu.pdf", $file->url(), "http://{$domain}/about",
            'tel:+62274123456', 'mailto:hello@example.com', 'https://another.test/nowhere', '//another.test/nowhere',
        ];
        $bad = [
            '/pricelist', '/secret', 'services', "http://{$domain}/gone",
            '/files/'.Str::uuid().'/old.pdf', 'www.another.test',
        ];
        $examples = ['#', 'https://example.com', 'http://shop.example.org/buy'];

        $text = fn (array $links) => implode('', array_map(fn (string $link) => '<p><a href="'.e($link).'">Read</a></p>', $links));
        // The draft links to itself, which is no problem to report.
        $right = $entries->create($this->pages, ['slug' => 'mine', 'title' => 'Mine', 'published' => 0, 'body' => $text([...$good, '/mine'])]);
        // The url field is read after the body. The words are an eleventh problem, one too many.
        $wrong = $entries->create($this->pages, [
            'slug' => 'wrong', 'title' => 'Wrong', 'published' => 1, 'link' => '/from-a-url-field',
            'body' => $text([...$bad, ...$examples, '/pricelist']).'<p>lorem ipsum</p>',
        ]);
        $this->drain();

        $this->assertSame([], $this->problems($right));
        $this->assertSame([
            ...array_map(fn (string $link) => "The link {$link} leads to no page that visitors can open.", $bad),
            ...array_map(fn (string $link) => "The link {$link} was left over from an example.", $examples),
            'The link /from-a-url-field leads to no page that visitors can open.',
        ], $this->problems($wrong));
    }

    public function test_leftover_words_and_pictures_with_no_alternative_text_are_named()
    {
        $oven = $this->file('oven.jpg', 'image/jpeg');
        $shop = $this->file('shop.jpg', 'image/jpeg', 'The shop front');
        $form = $this->file('form.pdf', 'application/pdf');

        $entries = app(EntryManager::class);
        $wrong = $entries->create($this->pages, [
            'slug' => 'wrong', 'title' => '[Insert title]', 'published' => 1,
            'body' => '<p>Visit us at [Your <strong>address</strong>] [sic] [additional] [1].</p><p>Lorem Ipsum dolor.</p>'
                .'<p><img src="/files/abc/our%20team.png" alt=""><img src="/files/abc/ok.png" alt="Our team"></p>',
            'photo' => $form->uuid,
            'content' => [
                ['type' => 'hero', 'data' => ['title' => '[NAMA ANDA]', 'picture' => $oven->uuid, 'button_text' => 'Call', 'button_link' => '/nowhere']],
                ['type' => 'picture', 'data' => ['picture' => $shop->uuid, 'caption' => 'Ring [Your phone number]']],
                ['type' => 'gallery', 'data' => ['pictures' => [$oven->uuid, $shop->uuid]]],
            ],
        ]);
        $fine = $entries->create($this->pages, [
            'slug' => 'fine', 'title' => 'Fine [2026]', 'published' => 1, 'body' => '<p>Nothing <a href="/wrong">wrong</a>.</p>', 'photo' => $shop->uuid,
            // Visitors don't get a hidden block, so nothing in it can trip them.
            'content' => [
                ['type' => 'hero', 'data' => ['title' => '[Insert title]', 'picture' => $oven->uuid, 'button_text' => 'Call', 'button_link' => '/nowhere'], 'hidden' => true],
                ['type' => 'text', 'data' => ['body' => '<p><a href="/gone">lorem ipsum</a></p>'], 'hidden' => true],
            ],
        ]);
        $this->drain();

        $alt = "has no alternative text, which is read aloud to people who can't see it.";
        $this->assertSame([
            'The link /nowhere leads to no page that visitors can open.',
            'The page still says "[Insert title]".',
            'The page still says "[Your address]".',
            'The page still says "Lorem Ipsum".',
            'The page still says "[NAMA ANDA]".',
            'The page still says "[Your phone number]".',
            "The picture our team.png {$alt}",
            "The picture oven.jpg {$alt}",
        ], $this->problems($wrong));
        $this->assertSame([], $this->problems($fine));

        // A check that fails leaves the form of the entry as it was.
        Exceptions::fake();
        $this->mock(PageCheck::class)->shouldReceive('problems')->andThrow(new RuntimeException('Broken.'));

        $this->assertSame([], $this->problems($wrong));
        Exceptions::assertReported(RuntimeException::class);
    }

    /**
     * What the form of the entry is given to say.
     *
     * @return list<string>
     */
    private function problems(int $entry): array
    {
        $found = [];
        $path = route('admin.models.entries.edit', ['model' => $this->pages, 'entry' => $entry], absolute: false);

        $this->get('http://'.$this->site->domains[0].$path)->assertOk()->assertInertia(function (Assert $page) use (&$found) {
            $found = $page->toArray()['props']['hookSlots']['entry_form'][0]['props']['problems'];
        });

        return $found;
    }

    private function file(string $name, string $mime, ?string $alt = null): File
    {
        return File::create([
            'folder' => '', 'original_name' => $name, 'path' => 'tests/'.Str::random(8).'-'.$name, 'mime' => $mime,
            'size' => 1, 'sha256' => hash('sha256', $name), 'alt' => $alt,
        ]);
    }
}
