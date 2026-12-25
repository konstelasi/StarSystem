<?php

namespace Tests\Feature\Website;

use App\Entries\HtmlCleaner;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Modules\Frontend\PresentedEntry;
use Modules\Frontend\ThemeManager;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The theme written out in the theme guide, made from the guide's own text
 * and rendered, so that what a person copies works.
 */
class ThemeGuideTest extends TestCase
{
    use RefreshDatabase;
    use WithWebsiteModule;

    public function test_the_guides_small_theme_is_accepted_and_renders()
    {
        $this->loadWebsiteModule();
        $root = sys_get_temp_dir().'/theme-guide-'.uniqid();
        $files = new Filesystem;

        $guide = str_replace("\r\n", "\n", (string) file_get_contents(base_path('docs/themes.md')));
        preg_match_all('/^`([a-z0-9\/.]+)`\n\n```[a-z]*\n(.*?)^```/ms', $guide, $blocks, PREG_SET_ORDER);

        try {
            foreach ($blocks as [, $path, $content]) {
                $files->ensureDirectoryExists(dirname("{$root}/plain/{$path}"));
                $files->put("{$root}/plain/{$path}", $content);
            }

            $manager = new ThemeManager($root, 'plain');
            // A hero that leads is the only main heading, so the example has to draw one.
            $this->assertStringContainsString("@if (\$block->leads)\n    <h1>", $guide);
            $this->assertSame([], $manager->problems());
            $theme = $manager->installed()['plain'];
            View::replaceNamespace('theme', [$theme->viewsPath()]);

            $entry = new PresentedEntry(1, 'https://site.test/bread', 'Rye bread', CarbonImmutable::parse('2026-01-02'), [
                'body' => ['label' => 'Body', 'type' => 'rich_text', 'value' => '<p>Dense.</p>', 'labels' => []],
                'price' => ['label' => 'Price', 'type' => 'number', 'value' => 6, 'labels' => []],
            ], app(HtmlCleaner::class));

            $data = [
                'site' => ['name' => 'Bakery', 'locale' => 'en', 'url' => 'https://site.test'],
                'theme' => $theme,
                'menu' => [['label' => 'Home', 'url' => 'https://site.test', 'current' => true]],
                'page' => ['title' => 'Bakery', 'description' => '', 'url' => 'https://site.test', 'head' => new HtmlString('<title>Bakery</title>')],
                'entry' => $entry,
                'entries' => [$entry],
                'route' => ['label' => 'News', 'path' => 'news'],
                'next' => 'https://site.test/news?after=x',
            ];

            foreach (['home' => 'Dense.', 'entry' => 'Price, 6', 'list' => 'Rye bread', '404' => 'Page not found'] as $template => $expected) {
                $html = view()->file((string) $theme->templatePath($template), $data)->render();
                $this->assertStringContainsString($expected, $html);
                $this->assertStringContainsString('style.css?v=1.0.0', $html);
                $this->assertStringContainsString('<title>Bakery</title>', $html);
            }

            $this->assertFileExists($theme->assetsPath().'/style.css');
        } finally {
            $files->deleteDirectory($root);
        }
    }
}
