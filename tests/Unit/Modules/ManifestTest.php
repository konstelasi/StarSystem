<?php

namespace Tests\Unit\Modules;

use App\Modules\InvalidManifest;
use App\Modules\Manifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ManifestTest extends TestCase
{
    public function test_it_reads_the_example_module()
    {
        $manifest = Manifest::load(dirname(__DIR__, 2).'/Fixtures/modules/Example');

        $this->assertSame('Example', $manifest->name);
        $this->assertSame('example', $manifest->slug);
        $this->assertSame('1.0.0', $manifest->version);
        $this->assertSame('^0.1', $manifest->requires);
        $this->assertSame('Modules\Example', $manifest->namespace);
        $this->assertSame('Modules\Example\ExampleServiceProvider', $manifest->provider);
        $this->assertSame('dist', $manifest->assets);
    }

    public function test_abilities_are_read_with_their_labels_and_named_after_the_module()
    {
        $manifest = Manifest::fromArray([...$this->valid(), 'slug' => 'paging-system', 'abilities' => ['view' => ' See submissions ', 'export_all' => 'Export everything']], '/tmp/Example');

        $this->assertSame(['view' => 'See submissions', 'export_all' => 'Export everything'], $manifest->abilities);
        $this->assertSame(
            ['paging-system.view' => 'See submissions', 'paging-system.export_all' => 'Export everything'],
            $manifest->qualifiedAbilities(),
        );
    }

    public function test_a_module_adds_no_abilities_unless_it_says_so()
    {
        $this->assertSame([], Manifest::fromArray($this->valid(), '/tmp/Example')->abilities);
        $this->assertSame([], Manifest::fromArray($this->valid(), '/tmp/Example')->qualifiedAbilities());
        $this->assertSame([], Manifest::fromArray([...$this->valid(), 'abilities' => []], '/tmp/Example')->abilities);
        $this->assertSame([], Manifest::load(dirname(__DIR__, 2).'/Fixtures/modules/Example')->abilities);
    }

    public function test_pages_are_read_with_their_defaults()
    {
        $manifest = Manifest::fromArray([...$this->withPages([['style' => 'css/page.css', 'icon' => 'globe', 'group' => 'Content']]), 'ui' => 2], '/tmp/Example');

        $this->assertSame(2, $manifest->ui);
        $this->assertCount(1, $manifest->pages);
        $this->assertSame('css/page.css', $manifest->pages[0]->style);
        $this->assertSame('globe', $manifest->pages[0]->icon);
        $this->assertSame('Content', $manifest->pages[0]->group);
        $this->assertSame('example.view', $manifest->pages[0]->qualifiedAbility($manifest->slug));

        $plain = Manifest::fromArray($this->withPages([[]]), '/tmp/Example')->pages[0];

        $this->assertSame(['puzzle', 'Build', null], [$plain->icon, $plain->group, $plain->style]);
    }

    public function test_a_module_without_pages_needs_no_ui_number()
    {
        $manifest = Manifest::fromArray($this->valid(), '/tmp/Example');

        $this->assertSame(0, $manifest->ui);
        $this->assertSame([], $manifest->pages);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidPages(): array
    {
        return [
            'no ui number' => [['ui' => null], '"ui" must be a whole number'],
            'ui as text' => [['ui' => '1'], '"ui" must be a whole number'],
            'no assets folder' => [['assets' => null], 'needs "assets"'],
            'pages as an object' => [['pages' => ['list' => []]], 'must be a list'],
            'too many pages' => [['pages' => array_fill(0, 11, [])], 'at most 10'],
            'duplicate key' => [['pages' => [self::page(), self::page()]], 'Two pages'],
            'bad key' => [['pages' => [self::page(['key' => 'Site_2'])]], '"key"'],
            'no title' => [['pages' => [self::page(['title' => ' '])]], '"title"'],
            'unknown icon' => [['pages' => [self::page(['icon' => 'rocket'])]], 'unknown "icon"'],
            'unknown group' => [['pages' => [self::page(['group' => 'Extras'])]], 'unknown "group"'],
            'no ability' => [['pages' => [self::page(['ability' => null])]], 'needs an "ability"'],
            'undeclared ability' => [['pages' => [self::page(['ability' => 'delete'])]], 'needs an "ability"'],
            'script outside the assets folder' => [['pages' => [self::page(['script' => '../src/page.js'])]], '"script"'],
            'absolute script' => [['pages' => [self::page(['script' => '/page.js'])]], '"script"'],
            'script that is not a script' => [['pages' => [self::page(['script' => 'page.php'])]], '"script"'],
            'style outside the assets folder' => [['pages' => [self::page(['style' => '../page.css'])]], '"style"'],
            'bad component name' => [['pages' => [self::page(['component' => 'My Page'])]], '"component"'],
            'props outside the namespace' => [['pages' => [self::page(['props' => 'App\Models\User'])]], 'class in the module'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('invalidPages')]
    public function test_invalid_pages_say_what_is_wrong(array $override, string $message)
    {
        $data = array_filter([...$this->withPages([[]]), ...$override], fn ($value) => $value !== null);

        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage($message);

        Manifest::fromArray($data, '/tmp/Example');
    }

    public function test_a_core_area_name_is_fine_for_a_module_that_adds_no_abilities()
    {
        $manifest = Manifest::fromArray([...$this->valid(), 'slug' => 'users'], '/tmp/Example');

        $this->assertSame('users', $manifest->slug);
    }

    public function test_it_reads_what_a_module_adds()
    {
        $manifest = Manifest::fromArray([
            ...$this->withPages([[]]),
            '$schema' => './module.schema.json',
            'manifest' => 1,
            'points' => ['entry_check', 'view_slot', 'block_type'],
            'field_types' => ['date_range' => ' Date range '],
            'bundled' => false,
        ], '/tmp/Example');

        $this->assertSame(['entry_check', 'view_slot', 'block_type'], $manifest->points);
        $this->assertSame(['date_range' => 'Date range'], $manifest->fieldTypes);
        $this->assertSame([], $manifest->ignored);
    }

    public function test_keys_nobody_reads_are_listed()
    {
        $manifest = Manifest::fromArray([...$this->withPages([['colour' => 'red']]), 'pionts' => []], '/tmp/Example');

        $this->assertSame(['pionts', 'pages.overview.colour'], $manifest->ignored);
    }

    public function test_a_newer_format_is_refused_before_anything_else_is_read()
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('"manifest" is 2, which needs a newer StarSystem.');

        Manifest::fromArray(['manifest' => 2], '/tmp/Example');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidAdditions(): array
    {
        return [
            'format as text' => [['manifest' => '1'], '"manifest" must be a whole number'],
            'unknown point' => [['points' => ['entry_saved']], '"points" can hold'],
            'repeated point' => [['points' => ['entry_check', 'entry_check']], 'each once'],
            'field types without assets' => [['field_types' => ['rating' => 'Rating']], 'needs "assets"'],
            'field types without ui' => [['field_types' => ['rating' => 'Rating'], 'assets' => 'dist'], '"ui" must be a whole number'],
            'view slot without ui' => [['points' => ['view_slot'], 'assets' => 'dist'], '"ui" must be a whole number'],
            'field types as a list' => [['field_types' => ['rating']], '"field_types" must be an object'],
            'bad field type name' => [['field_types' => ['Rating' => 'Rating']], 'A field type name'],
            'field type without a label' => [['field_types' => ['rating' => '']], 'needs a label'],
        ];
    }

    /**
     * @param  array<string, mixed>  $additions
     */
    #[DataProvider('invalidAdditions')]
    public function test_invalid_additions_say_what_is_wrong(array $additions, string $message)
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage($message);

        Manifest::fromArray([...$this->valid(), ...$additions], '/tmp/Example');
    }

    public function test_a_folder_without_a_manifest_is_rejected()
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('no module.json');

        Manifest::load(__DIR__);
    }

    public function test_broken_json_is_rejected()
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage("isn't valid JSON");

        Manifest::fromJson('{"name": ', '/tmp');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): array
    {
        return [
            'no name' => [['name' => null], '"name" is missing'],
            'name not StudlyCase' => [['name' => 'my module'], 'StudlyCase'],
            'bad slug' => [['slug' => 'Example_Module'], '"slug"'],
            'bad version' => [['version' => 'latest'], '"version"'],
            'no requires' => [['requires' => null], '"requires.starsystem"'],
            'bad requires' => [['requires' => ['starsystem' => 'soon']], '"requires.starsystem"'],
            'provider outside namespace' => [['provider' => 'App\Providers\AppServiceProvider'], 'namespace'],
            'core namespace' => [['namespace' => 'App\Modules', 'provider' => 'App\Modules\Evil'], 'belongs to StarSystem'],
            'assets outside module' => [['assets' => '../../public'], '"assets"'],
            'absolute assets' => [['assets' => 'C:/Windows'], '"assets"'],
            'abilities as a list' => [['abilities' => ['view']], 'object of short names'],
            'ability name with capitals' => [['abilities' => ['View' => 'See submissions']], 'An ability name must be'],
            'ability name too long' => [['abilities' => [str_repeat('a', 33) => 'See submissions']], 'An ability name must be'],
            'ability label empty' => [['abilities' => ['view' => '  ']], 'needs a label'],
            'ability label not text' => [['abilities' => ['view' => 5]], 'needs a label'],
            'ability label too long' => [['abilities' => ['view' => str_repeat('x', 121)]], 'needs a label'],
            'too many abilities' => [['abilities' => array_combine(array_map(fn (int $n) => "ability_{$n}", range(1, 21)), array_fill(0, 21, 'Does something'))], 'at most 20'],
            'bundled as text' => [['bundled' => 'yes'], '"bundled"'],
            'slug is one of the core areas' => [['slug' => 'users', 'abilities' => ['view' => 'See submissions']], "StarSystem's own abilities"],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('invalid')]
    public function test_invalid_manifests_say_what_is_wrong(array $override, string $message)
    {
        $data = array_filter([...$this->valid(), ...$override], fn ($value) => $value !== null);

        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage($message);

        Manifest::fromArray($data, '/tmp/Example');
    }

    /**
     * @param  list<array<string, mixed>>  $pages  What each page changes of a good one.
     * @return array<string, mixed>
     */
    private function withPages(array $pages): array
    {
        return [...$this->valid(), 'assets' => 'dist', 'abilities' => ['view' => 'See it'], 'ui' => 1, 'pages' => array_map(self::page(...), $pages)];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function page(array $override = []): array
    {
        return array_filter([
            'key' => 'overview',
            'title' => 'Overview',
            'ability' => 'view',
            'script' => 'page.js',
            'component' => 'Overview',
            'props' => 'Modules\Example\OverviewProps',
            ...$override,
        ], fn ($value) => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function valid(): array
    {
        return [
            'name' => 'Example',
            'slug' => 'example',
            'version' => '1.0.0',
            'requires' => ['starsystem' => '^0.1'],
            'provider' => 'Modules\Example\ExampleServiceProvider',
        ];
    }
}
