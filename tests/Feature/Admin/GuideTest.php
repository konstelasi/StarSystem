<?php

namespace Tests\Feature\Admin;

use App\Help\Guides;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class GuideTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->asSite($this->defaultSite());
    }

    public function test_every_listed_guide_exists_and_opens()
    {
        $this->actingAs(User::factory()->create());

        foreach (app(Guides::class)->files() as $name => $file) {
            $this->assertFileExists($file);

            $this->get(route('admin.guides.show', $name))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('admin/Guide')
                ->where('title', app(Guides::class)->title($name))
                ->where('html', fn (string $html) => str_contains($html, '<h1>') && ! str_contains($html, 'href="..')));
        }
    }

    public function test_only_listed_guides_are_served_and_only_to_those_signed_in()
    {
        $this->get(route('admin.guides.show', 'modules'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create());
        $this->get('/admin/guides/nothing')->assertNotFound();
        $this->get('/admin/guides/..%2FREADME')->assertNotFound();
        $this->get('/admin/guides/../README')->assertNotFound();
    }

    public function test_html_and_links_into_the_source_are_taken_out()
    {
        $folder = sys_get_temp_dir().'/guides-'.uniqid();
        mkdir($folder.'/docs', recursive: true);
        file_put_contents($folder.'/docs/modules.md', <<<'MD'
            # Test

            <script>alert(1)</script>

            [web](https://example.com) [api](content-api.md#using-a-key) [readme](../README.md) [bad](javascript:alert(1))
            MD);
        $base = $this->app->basePath();
        $this->app->setBasePath($folder);

        try {
            $html = app(Guides::class)->html('modules');
        } finally {
            $this->app->setBasePath($base);
            unlink($folder.'/docs/modules.md');
            rmdir($folder.'/docs');
            rmdir($folder);
        }

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<a href="https://example.com">web</a>', $html);
        $this->assertStringContainsString('<a href="/admin/guides/content-api">api</a>', $html);
        $this->assertStringContainsString(' readme ', $html);
    }
}
