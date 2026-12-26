<?php

namespace App\Modules;

use App\Access\Ability;
use JsonException;

/**
 * A module's module.json, checked. Anything a module could get wrong is
 * reported here with a message an admin can act on, before any of its
 * PHP runs.
 *
 *     {
 *         "manifest": 1,                     // optional, the version of this format
 *         "name": "Example",                 // folder name, StudlyCase
 *         "slug": "example",                 // identity in URLs, the database and extension keys
 *         "version": "1.0.0",
 *         "description": "What it does.",
 *         "author": "Someone",
 *         "requires": { "starsystem": "^0.1" },
 *         "namespace": "Modules\\Example",   // optional, this is the default
 *         "provider": "Modules\\Example\\ExampleServiceProvider",
 *         "assets": "dist",                  // optional, served at /_modules/example/…
 *         "abilities": {                     // optional, what a role can be given for this module
 *             "view": "See submissions"      // becomes the ability "example.view"
 *         },
 *         "points": ["entry_check"],         // optional, the extension points the module attaches to
 *         "field_types": {                   // optional, the field types the module adds
 *             "rating": "Rating"             // becomes the type "example.rating"
 *         },
 *         "tools": {                         // optional, tools for connected AI apps, see ModuleTool
 *             "count": {                     // apps see it as "example-count"
 *                 "title": "Count submissions",
 *                 "description": "Gives how many submissions wait for an answer.",
 *                 "ability": "view",         // one of "abilities"
 *                 "does": "reads"
 *             }
 *         },
 *         "bundled": false,                  // optional, true in a module that ships with StarSystem
 *         "ui": 1,                           // the UI contract its scripts were built for
 *         "pages": [{                        // optional, admin pages at /admin/pages/example/…
 *             "key": "submissions",
 *             "title": "Submissions",
 *             "icon": "file-text",           // optional
 *             "group": "Content",            // optional, the sidebar group
 *             "ability": "view",             // one of "abilities"
 *             "script": "page.js",           // a prebuilt ES module in "assets"
 *             "style": "page.css",           // optional
 *             "component": "Submissions",    // the script's named export
 *             "props": "Modules\\Example\\SubmissionsProps"
 *         }]
 *     }
 *
 * "ui" and "assets" are required with "pages", "field_types" or the point
 * "view_slot", which all put the module's scripts on a page. A key nobody
 * reads is ignored, and the Modules page says so.
 *
 * Classes under the namespace load from the module's src/ folder.
 */
final class Manifest
{
    public const FILE = 'module.json';

    /** The newest version of the module.json format this StarSystem reads. */
    public const CURRENT = 1;

    /** The extension points a module can attach to, by their names in "points". */
    public const POINTS = ['entry_written', 'entry_check', 'model_guard', 'view_slot', 'block_type', 'page_check'];

    /** The keys that are read. Any other is ignored and named to the owner. */
    private const KEYS = ['$schema', 'manifest', 'name', 'slug', 'version', 'description', 'author', 'requires', 'namespace', 'provider', 'assets', 'abilities', 'points', 'field_types', 'tools', 'ui', 'pages', 'bundled'];

    private const PAGE_KEYS = ['key', 'title', 'icon', 'group', 'ability', 'script', 'style', 'component', 'props'];

    /** Root namespaces a module can't claim, so it can't pose as core code. */
    private const RESERVED_NAMESPACES = ['App', 'Database', 'Tests', 'Illuminate', 'Laravel', 'StarDust', 'Inertia'];

    /** Most abilities one module may add, so a role's page stays readable. */
    private const MOST_ABILITIES = 20;

    /** Most field types one module may add, so the builder's list stays readable. */
    private const MOST_FIELD_TYPES = 20;

    /** Most tools one module may offer, so a person can read them all before ticking one. */
    private const MOST_TOOLS = 10;

    /** Most admin pages one module may add, so the sidebar stays usable. */
    private const MOST_PAGES = 10;

    /** The icons a page may name, mapped to components by the admin. */
    public const PAGE_ICONS = ['globe', 'puzzle', 'file-text', 'layout-grid', 'settings', 'users', 'shield-check', 'images', 'blocks', 'activity'];

    /** The sidebar groups a page may sit in. */
    public const PAGE_GROUPS = ['Content', 'Build', 'System'];

    /**
     * @param  array<string, string>  $abilities  The abilities the module adds, by short name, each with the label the Roles page shows.
     * @param  list<string>  $points  The extension points the module says it attaches to.
     * @param  array<string, string>  $fieldTypes  The field types the module adds, by short name, each with its label.
     * @param  int  $ui  The version of the UI contract its scripts were built for, 0 when it puts none on a page.
     * @param  list<ModulePage>  $pages  The module's admin pages.
     * @param  array<string, ModuleTool>  $tools  The tools it offers AI apps, by short name.
     * @param  bool  $bundled  Whether the module ships with StarSystem.
     * @param  list<string>  $ignored  Keys in the file that nothing reads.
     * @param  string|null  $package  The Composer package the module is, null for a folder in modules/.
     */
    private function __construct(
        public readonly string $name,
        public readonly string $slug,
        public readonly string $version,
        public readonly string $description,
        public readonly string $author,
        public readonly string $requires,
        public readonly string $namespace,
        public readonly string $provider,
        public readonly ?string $assets,
        public readonly array $abilities,
        public readonly array $points,
        public readonly array $fieldTypes,
        public readonly int $ui,
        public readonly array $pages,
        public readonly array $tools,
        public readonly bool $bundled,
        public readonly array $ignored,
        public readonly string $path,
        public readonly ?string $package,
    ) {}

    /**
     * Reads the manifest in $directory.
     *
     * @throws InvalidManifest
     */
    public static function load(string $directory, ?string $package = null): self
    {
        $file = $directory.DIRECTORY_SEPARATOR.self::FILE;

        if (! is_file($file)) {
            throw new InvalidManifest('The module has no '.self::FILE.'.');
        }

        return self::fromJson((string) file_get_contents($file), $directory, $package);
    }

    /**
     * @throws InvalidManifest
     */
    public static function fromJson(string $json, string $directory, ?string $package = null): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidManifest(self::FILE." isn't valid JSON: {$e->getMessage()}.");
        }

        if (! is_array($data)) {
            throw new InvalidManifest(self::FILE.' must be a JSON object.');
        }

        return self::fromArray($data, $directory, $package);
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws InvalidManifest
     */
    public static function fromArray(array $data, string $directory, ?string $package = null): self
    {
        // Before anything else, since a newer format may differ anywhere.
        self::format($data['manifest'] ?? 1);

        $name = self::string($data, 'name');
        $slug = self::string($data, 'slug');
        $version = self::string($data, 'version');
        $provider = self::string($data, 'provider');
        $requires = is_array($data['requires'] ?? null) ? ($data['requires']['starsystem'] ?? null) : null;
        $namespace = $data['namespace'] ?? "Modules\\{$name}";
        $assets = $data['assets'] ?? null;
        $abilities = self::abilities($data['abilities'] ?? [], $slug);

        if (! preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/', $name)) {
            throw new InvalidManifest('"name" must be the module\'s folder name in StudlyCase, like "PagingSystem".');
        }

        if (! preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', $slug) || strlen($slug) > 64) {
            throw new InvalidManifest('"slug" must be lowercase letters, digits and dashes, like "paging-system".');
        }

        if (! VersionConstraint::isVersion($version)) {
            throw new InvalidManifest('"version" must be a version like 1.2.3.');
        }

        if (! is_string($requires) || ! VersionConstraint::isValid($requires)) {
            throw new InvalidManifest('"requires.starsystem" must be a version constraint like "^0.1".');
        }

        if (! is_string($namespace) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', trim($namespace, '\\'))) {
            throw new InvalidManifest('"namespace" must be a PHP namespace like "Modules\\\\Example".');
        }

        $namespace = trim($namespace, '\\');
        $provider = ltrim($provider, '\\');

        if (in_array(explode('\\', $namespace)[0], self::RESERVED_NAMESPACES, true)) {
            throw new InvalidManifest("\"namespace\" can't be {$namespace}, which belongs to StarSystem or its libraries.");
        }

        // The provider must load from the module's own src/, not from the
        // app or another module.
        if (! str_starts_with($provider, $namespace.'\\')) {
            throw new InvalidManifest("\"provider\" must be a class in the module's namespace, {$namespace}.");
        }

        if ($assets !== null && (! is_string($assets) || ! self::isRelativePath($assets))) {
            throw new InvalidManifest('"assets" must be a folder inside the module, like "dist".');
        }

        $pages = self::pages($data['pages'] ?? [], $abilities, $namespace, $assets !== null);
        $tools = self::tools($data['tools'] ?? [], $abilities, $slug, $name);
        $points = self::points($data['points'] ?? []);
        $fieldTypes = self::fieldTypes($data['field_types'] ?? []);
        $ui = $data['ui'] ?? null;
        $scripted = $pages !== [] || $fieldTypes !== [] || in_array('view_slot', $points, true);

        if ($scripted && $assets === null) {
            throw new InvalidManifest('A module with field types or the point view_slot needs "assets", the folder their scripts are in.');
        }

        if ($scripted && (! is_int($ui) || $ui < 1)) {
            throw new InvalidManifest('"ui" must be a whole number from 1 in a module with pages, field types or the point view_slot. It says which version of the UI contract its scripts were built for.');
        }

        $bundled = $data['bundled'] ?? false;

        if (! is_bool($bundled)) {
            throw new InvalidManifest('"bundled" must be true or false.');
        }

        return new self(
            name: $name,
            slug: $slug,
            version: $version,
            description: is_string($data['description'] ?? null) ? $data['description'] : '',
            author: is_string($data['author'] ?? null) ? $data['author'] : '',
            requires: $requires,
            namespace: $namespace,
            provider: $provider,
            assets: $assets === null ? null : trim($assets, '/'),
            abilities: $abilities,
            points: $points,
            fieldTypes: $fieldTypes,
            ui: $scripted ? $ui : 0,
            pages: $pages,
            tools: $tools,
            bundled: $bundled && $package === null,
            ignored: self::ignored($data),
            path: $directory,
            package: $package,
        );
    }

    /**
     * The module's abilities as they are named on the Roles page and in a
     * route's `can:`, "slug.name" with the label for each.
     *
     * @return array<string, string>
     */
    public function qualifiedAbilities(): array
    {
        $qualified = [];

        foreach ($this->abilities as $name => $label) {
            $qualified["{$this->slug}.{$name}"] = $label;
        }

        return $qualified;
    }

    /**
     * The public URL of a file in the module's assets folder. It changes with
     * the version and with the file, so a browser never keeps an old copy.
     */
    public function assetUrl(string $path): string
    {
        $path = ltrim($path, '/');
        $file = $this->assetsPath().DIRECTORY_SEPARATOR.$path;
        // Its time and size, which cost no read of the file.
        $mark = $this->assets !== null && is_file($file) ? '-'.hash('xxh32', filemtime($file).'.'.filesize($file)) : '';

        return url('_modules/'.$this->slug.'/'.$path).'?v='.rawurlencode($this->version).$mark;
    }

    public function sourcePath(): string
    {
        return $this->path.DIRECTORY_SEPARATOR.'src';
    }

    /**
     * The libraries a module in modules/ carries, as Composer laid them out
     * when its zip was built.
     */
    public function librariesPath(): string
    {
        return $this->path.DIRECTORY_SEPARATOR.'vendor';
    }

    /**
     * Module migrations live here and run when the module is enabled.
     */
    public function migrationsPath(): string
    {
        return $this->path.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';
    }

    public function assetsPath(): ?string
    {
        return $this->assets === null ? null : $this->path.DIRECTORY_SEPARATOR.$this->assets;
    }

    /**
     * @throws InvalidManifest
     */
    private static function format(mixed $format): void
    {
        if (! is_int($format) || $format < 1) {
            throw new InvalidManifest('"manifest" must be a whole number, the version of module.json the file follows.');
        }

        if ($format > self::CURRENT) {
            throw new InvalidManifest("\"manifest\" is {$format}, which needs a newer StarSystem.");
        }
    }

    /**
     * @return list<string>
     *
     * @throws InvalidManifest
     */
    private static function points(mixed $declared): array
    {
        if ($declared === [] || $declared === null) {
            return [];
        }

        $wrong = new InvalidManifest('"points" can hold entry_written, entry_check, model_guard, view_slot, block_type and page_check, each once.');

        if (! is_array($declared) || ! array_is_list($declared)) {
            throw $wrong;
        }

        $points = [];

        foreach ($declared as $point) {
            if (! is_string($point) || ! in_array($point, self::POINTS, true) || in_array($point, $points, true)) {
                throw $wrong;
            }

            $points[] = $point;
        }

        return $points;
    }

    /**
     * @return array<string, string>
     *
     * @throws InvalidManifest
     */
    private static function fieldTypes(mixed $declared): array
    {
        if ($declared === [] || $declared === null) {
            return [];
        }

        if (! is_array($declared) || array_is_list($declared)) {
            throw new InvalidManifest('"field_types" must be an object of short names and labels, like {"date_range": "Date range"}.');
        }

        if (count($declared) > self::MOST_FIELD_TYPES) {
            throw new InvalidManifest('"field_types" can hold at most '.self::MOST_FIELD_TYPES.'.');
        }

        $types = [];

        foreach ($declared as $name => $label) {
            if (! is_string($name) || ! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
                throw new InvalidManifest('A field type name must be lowercase letters, digits and underscores, like "rating" or "date_range".');
            }

            if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 120) {
                throw new InvalidManifest("The field type \"{$name}\" needs a label of up to 120 characters for the model builder.");
            }

            $types[$name] = trim($label);
        }

        return $types;
    }

    /**
     * The keys nothing reads, a page's named as "pages.{key}.{name}", so a
     * misspelt one doesn't go unnoticed. Runs after the file passed its checks.
     *
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private static function ignored(array $data): array
    {
        $ignored = array_map(strval(...), array_keys(array_diff_key($data, array_flip(self::KEYS))));

        foreach ($data['pages'] ?? [] as $page) {
            foreach (array_keys(array_diff_key($page, array_flip(self::PAGE_KEYS))) as $name) {
                $ignored[] = "pages.{$page['key']}.{$name}";
            }
        }

        return $ignored;
    }

    /**
     * @return array<string, string>
     *
     * @throws InvalidManifest
     */
    private static function abilities(mixed $declared, string $slug): array
    {
        if ($declared === [] || $declared === null) {
            return [];
        }

        if (! is_array($declared) || array_is_list($declared)) {
            throw new InvalidManifest('"abilities" must be an object of short names and labels, like {"view": "See submissions"}.');
        }

        if (count($declared) > self::MOST_ABILITIES) {
            throw new InvalidManifest('"abilities" can hold at most '.self::MOST_ABILITIES.'.');
        }

        // An ability is named after the module, so a module named like one
        // of StarSystem's own areas would speak for it.
        if (in_array($slug, Ability::areas(), true)) {
            throw new InvalidManifest("\"slug\" can't be \"{$slug}\" in a module that adds abilities, since that name belongs to StarSystem's own abilities.");
        }

        $abilities = [];

        foreach ($declared as $name => $label) {
            if (! is_string($name) || ! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
                throw new InvalidManifest('An ability name must be lowercase letters, digits and underscores, like "view" or "export_all".');
            }

            if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 120) {
                throw new InvalidManifest("The ability \"{$name}\" needs a label of up to 120 characters for the Roles page.");
            }

            $abilities[$name] = trim($label);
        }

        return $abilities;
    }

    /**
     * @param  array<string, string>  $abilities
     * @return array<string, ModuleTool>
     *
     * @throws InvalidManifest
     */
    private static function tools(mixed $declared, array $abilities, string $slug, string $module): array
    {
        if ($declared === [] || $declared === null) {
            return [];
        }

        if (! is_array($declared) || array_is_list($declared)) {
            throw new InvalidManifest('"tools" must be an object of tools by short name.');
        }

        if (count($declared) > self::MOST_TOOLS) {
            throw new InvalidManifest('"tools" can hold at most '.self::MOST_TOOLS.'.');
        }

        $tools = [];

        foreach ($declared as $name => $data) {
            $tools[$name] = ModuleTool::read((string) $name, $data, $slug, $module, $abilities);
        }

        return $tools;
    }

    /**
     * @param  array<string, string>  $abilities
     * @return list<ModulePage>
     *
     * @throws InvalidManifest
     */
    private static function pages(mixed $declared, array $abilities, string $namespace, bool $hasAssets): array
    {
        if ($declared === [] || $declared === null) {
            return [];
        }

        if (! is_array($declared) || ! array_is_list($declared)) {
            throw new InvalidManifest('"pages" must be a list of pages.');
        }

        if (count($declared) > self::MOST_PAGES) {
            throw new InvalidManifest('"pages" can hold at most '.self::MOST_PAGES.'.');
        }

        if (! $hasAssets) {
            throw new InvalidManifest('A module with pages needs "assets", the folder their scripts are in.');
        }

        $pages = [];

        foreach ($declared as $data) {
            $page = self::page(is_array($data) ? $data : [], $abilities, $namespace);

            if (isset($pages[$page->key])) {
                throw new InvalidManifest("Two pages have the key \"{$page->key}\".");
            }

            $pages[$page->key] = $page;
        }

        return array_values($pages);
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $abilities
     *
     * @throws InvalidManifest
     */
    private static function page(array $data, array $abilities, string $namespace): ModulePage
    {
        $key = $data['key'] ?? null;
        $title = $data['title'] ?? null;
        $icon = $data['icon'] ?? 'puzzle';
        $group = $data['group'] ?? 'Build';
        $ability = $data['ability'] ?? null;
        $script = $data['script'] ?? null;
        $style = $data['style'] ?? null;
        $component = $data['component'] ?? null;
        $props = $data['props'] ?? null;

        if (! is_string($key) || ! preg_match('/^[a-z]+(?:-[a-z]+)*$/D', $key) || strlen($key) > 32) {
            throw new InvalidManifest('A page\'s "key" must be lowercase words joined by hyphens, up to 32 characters.');
        }

        if (! is_string($title) || trim($title) === '' || mb_strlen($title) > 60) {
            throw new InvalidManifest("The page \"{$key}\" needs a \"title\" of up to 60 characters.");
        }

        if (! in_array($icon, self::PAGE_ICONS, true)) {
            throw new InvalidManifest("The page \"{$key}\" has an unknown \"icon\". Use one of ".implode(', ', self::PAGE_ICONS).'.');
        }

        if (! in_array($group, self::PAGE_GROUPS, true)) {
            throw new InvalidManifest("The page \"{$key}\" has an unknown \"group\". Use one of ".implode(', ', self::PAGE_GROUPS).'.');
        }

        // Without an ability the page would open to every member of the site,
        // Viewers included.
        if (! is_string($ability) || ! array_key_exists($ability, $abilities)) {
            throw new InvalidManifest("The page \"{$key}\" needs an \"ability\", one the module declares under \"abilities\".");
        }

        if (! self::isAssetFile($script, 'js')) {
            throw new InvalidManifest("The page \"{$key}\" needs a \"script\", a .js file inside the assets folder.");
        }

        if ($style !== null && ! self::isAssetFile($style, 'css')) {
            throw new InvalidManifest("The \"style\" of the page \"{$key}\" must be a .css file inside the assets folder.");
        }

        if (! is_string($component) || ! preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/D', $component)) {
            throw new InvalidManifest("The page \"{$key}\" needs a \"component\", the name its script exports the page under.");
        }

        $props = is_string($props) ? ltrim($props, '\\') : '';

        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $props) || ! str_starts_with($props, $namespace.'\\')) {
            throw new InvalidManifest("The page \"{$key}\" needs \"props\", a class in the module's namespace, {$namespace}.");
        }

        /** @var class-string<ModulePageProps> $props */
        return new ModulePage($key, trim($title), $icon, $group, $ability, $script, $style, $component, $props);
    }

    /**
     * A plain relative path to a file of one type: no parent folders, hidden
     * files, query strings or backslashes.
     *
     * @phpstan-assert-if-true string $path
     */
    private static function isAssetFile(mixed $path, string $extension): bool
    {
        return is_string($path)
            && preg_match('#^(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.'.$extension.'$#D', $path) === 1;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidManifest("\"{$key}\" is missing from ".self::FILE.'.');
        }

        return trim($value);
    }

    private static function isRelativePath(string $path): bool
    {
        $path = trim($path, '/');

        return $path !== ''
            && ! str_contains($path, '\\')
            && ! preg_match('/^[A-Za-z]:/', $path)
            && ! in_array('..', explode('/', $path), true);
    }
}
