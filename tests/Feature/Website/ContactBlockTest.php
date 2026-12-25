<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Frontend\Contact\VisitorMessage;
use Modules\Frontend\ThemeManager;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The contact form where a block puts it on its page. One scenario, because a
 * StarDust test costs set-up and a drain however small.
 */
class ContactBlockTest extends TestCase
{
    use RefreshDatabase, UsesStarDust, WithWebsiteModule;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_the_form_stands_at_the_block_on_its_own_page_only()
    {
        $pages = app(SchemaManager::class)->createModel(new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'content', 'Content', 'blocks'),
        ]))->model;

        $block = fn (string $id, string $heading) => ['id' => $id, 'type' => 'frontend.contact', 'data' => ['title' => $heading, 'text' => 'We answer <quickly>.']];
        $text = fn (string $id, string $words) => ['id' => $id, 'type' => 'text', 'data' => ['body' => "<p>{$words}</p>"]];
        $entries = app(EntryManager::class);
        $content = [
            $text('aaaaaaaa', 'Above the form.'),
            $block('bbbbbbbb', 'Write to us'),
            $text('cccccccc', 'Below the form.'),
            $block('dddddddd', 'Write again'),
        ];
        $saved = ['slug' => 'contact', 'title' => 'Contact', 'published' => 1, 'content' => $content];
        $contact = $entries->create($pages, $saved);
        $entries->create($pages, ['slug' => 'about', 'title' => 'About', 'published' => 1, 'content' => [
            $block('eeeeeeee', 'Not here'),
            $text('ffffffff', 'Our story.'),
        ]]);
        $this->drain();
        $this->publish($pages);
        $this->choose('contact');

        // Once, at the first such block, between the texts around it.
        $html = (string) $this->visit('/contact')->assertOk()
            ->assertSeeInOrder(['Above the form.', '<h2>Write to us</h2>', 'We answer &lt;quickly&gt;.', '<section id="contact-form"', 'Below the form.'], false)
            ->assertDontSee('Write again')
            ->assertDontSee('contact-form-place')
            ->assertDontSee('block-dddddddd', false)
            ->getContent();
        $this->assertSame(1, substr_count($html, '<form '));

        $this->visit('/contact.md')->assertOk()
            ->assertSee('## Write to us', false)
            ->assertDontSee('Write again')
            ->assertDontSee('Send');

        // Another page shows nothing of the block, to visitors or in what is read from it.
        $this->visit('/about')->assertOk()->assertSee('Our story.')
            ->assertDontSee('Not here')
            ->assertDontSee('<form', false)
            ->assertSee('<meta name="description" content="Our story.">', false);
        $this->visit('/about.md')->assertOk()->assertDontSee('Not here');

        // A refused message and the thank-you come at the block.
        $fields = ['page' => 'contact', 'name' => '', 'email' => 'sari@mail.example', 'message' => 'Do you bake for weddings?'];
        $this->post($this->address('/_contact'), $fields)->assertStatus(422)
            ->assertSeeInOrder(['Above the form.', 'Write your name.', 'Do you bake for weddings?', 'Below the form.'])
            ->assertSee('aria-describedby="contact-name-problem"', false);
        $this->post($this->address('/_contact'), [...$fields, 'name' => 'Sari'])->assertStatus(303)->assertHeader('Location', '/contact?sent=1#contact-form');
        $this->assertSame('Sari', VisitorMessage::query()->sole()->name);
        $this->visit('/contact?sent=1')->assertSeeInOrder(['Above the form.', 'Thank you. Your message has been sent.', 'Below the form.'])->assertDontSee('<form ', false);

        // The preview of a draft shows the block's form with its button off.
        $entries->update($pages, $contact, [...$saved, 'published' => 0]);
        $this->drain();
        $this->actingAs(User::factory()->installOwner()->create());
        $preview = $this->address(route('frontend.preview', ['model' => $pages, 'entry' => $contact], absolute: false)).'?beside=1';
        $this->get($preview)->assertOk()->assertSee('<div id="block-bbbbbbbb"', false)->assertSee('<button type="submit" disabled >', false);
        $this->app['auth']->forgetGuards();
        $entries->update($pages, $contact, $saved);
        $this->drain();

        $this->assertThemesDecideHowTheyShowIt();
        $this->assertTheWebsitePageKnowsTheFormShows();

        // Hidden, the block holds the form no longer, so it stands where the
        // theme puts it, and a theme that prints none shows none.
        $entries->update($pages, $contact, [...$saved, 'content' => [$content[0], [...$content[1], 'hidden' => true], $content[2]]]);
        $this->drain();
        $this->visit('/contact')->assertOk()->assertSeeInOrder(['Below the form.', '<form '], false)->assertDontSee('Write to us')->assertDontSee('block-bbbbbbbb', false);
        $this->visit('/contact.md')->assertOk()->assertDontSee('Write to us');
        $this->useTheme(['entry' => '{!! $entry->html(\'content\') !!}'], function (): void {
            $this->visit('/contact')->assertOk()->assertSee('Below the form.')->assertDontSee('<form', false);
        });
        $entries->update($pages, $contact, $saved);
        $this->drain();

        // With no page chosen there is no form, and the block shows nothing.
        $this->choose('');
        $this->visit('/contact')->assertOk()->assertSee('Below the form.')->assertDontSee('Write to us')->assertDontSee('<form', false);
    }

    /**
     * A theme with a template of its own for the block, and one that prints the
     * form and no blocks at all.
     */
    private function assertThemesDecideHowTheyShowIt(): void
    {
        $this->useTheme(['blocks/frontend/contact' => '<div class="own">{{ $form }}</div>'], function (): void {
            $html = (string) $this->visit('/contact')->assertOk()->assertSeeInOrder(['<div class="own">', '<form ', 'Below the form.'], false)->getContent();
            $this->assertSame(1, substr_count($html, '<form '));
        });

        $this->useTheme(['entry' => '<main>{{ $contact }}<p>{{ $entry->title }}</p></main>'], function (): void {
            $html = (string) $this->visit('/contact')->assertOk()->assertSeeInOrder(['<form ', '<p>Contact</p>'], false)->getContent();
            $this->assertSame(1, substr_count($html, '<form '));
            $this->assertStringNotContainsString('contact-form-place', $html);
        });

        // Printed ahead of the blocks, the form still comes once, at the block.
        $this->useTheme(['entry' => '<main>{{ $contact }}<p>Between.</p>{!! $entry->html(\'content\') !!}</main>'], function (): void {
            $html = (string) $this->visit('/contact')->assertOk()->assertSeeInOrder(['Between.', '<form '], false)->getContent();
            $this->assertSame(1, substr_count($html, '<form '));
        });
    }

    /**
     * A theme that never prints $contact still shows the form at a block, so the
     * Website page must not say that visitors don't see it.
     */
    private function assertTheWebsitePageKnowsTheFormShows(): void
    {
        $this->withoutVite();

        $this->useTheme(['home' => 'Home', 'entry' => '{!! $entry->html(\'content\') !!}'], function (): void {
            $this->actingAs(User::factory()->installOwner()->create());
            $shows = fn (): bool => collect($this->get($this->address('/admin/pages/frontend/site'))->assertOk()->inertiaProps('props.themes'))->firstWhere('name', 'default')['shows_contact_form'];

            $this->assertTrue($shows());
            $this->choose('');
            $this->assertFalse($shows());
            $this->choose('contact');
            $this->app['auth']->forgetGuards();
        });
    }

    /**
     * The default theme with some templates replaced, for as long as the check runs.
     *
     * @param  array<string, string>  $templates  By their path below views/.
     */
    private function useTheme(array $templates, Closure $check): void
    {
        $root = sys_get_temp_dir().'/contact-theme-'.uniqid();
        $files = new Filesystem;
        $files->copyDirectory(base_path('themes/default'), "{$root}/default");

        foreach ($templates as $name => $template) {
            $files->ensureDirectoryExists(dirname("{$root}/default/views/{$name}"));
            $files->put("{$root}/default/views/{$name}.blade.php", $template);
        }

        $this->app->instance(ThemeManager::class, new ThemeManager($root, 'default'));
        // A route keeps the controller it made, and with it the themes it was given.
        array_map(fn (Route $route) => $route->flushController(), iterator_to_array(RouteFacade::getRoutes()));

        try {
            $check();
        } finally {
            $files->deleteDirectory($root);
            $this->app->forgetInstance(ThemeManager::class);
            array_map(fn (Route $route) => $route->flushController(), iterator_to_array(RouteFacade::getRoutes()));
        }
    }

    private function publish(SchemaModel $pages): void
    {
        $field = fn (string $key) => SchemaField::query()->where('model_id', $pages->id)->where('key', $key)->sole()->id;
        $row = [
            'model_id' => $pages->id,
            'path' => '',
            'slug_field' => $field('slug'),
            'title_field' => $field('title'),
            'published_field' => $field('published'),
            'list' => false,
            'home_slug' => 'home',
            'label' => 'Pages',
        ];

        $this->site->update(['settings' => ['frontend' => ['routes' => [$row]], 'public_access' => ['models' => [$row]]]]);
    }

    private function choose(string $page): void
    {
        $settings = $this->site->refresh()->settings ?? [];
        $settings['frontend']['contact'] = ['page' => $page, 'email' => '', 'note' => ''];
        $this->site->update(['settings' => $settings]);
    }

    private function visit(string $path): TestResponse
    {
        return $this->get($this->address($path));
    }

    private function address(string $path): string
    {
        return 'http://'.$this->site->domains[0].$path;
    }
}
