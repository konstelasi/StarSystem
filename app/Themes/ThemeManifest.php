<?php

namespace App\Themes;

use App\Modules\VersionConstraint;
use JsonException;

/**
 * A theme's theme.json, checked. Anything a theme could get wrong is
 * reported here with a message an admin can act on, before any of its
 * templates run.
 *
 *     {
 *         "name": "Default",
 *         "version": "1.0.0",
 *         "description": "A plain starter theme.",
 *         "author": "Someone",
 *         "requires": { "starsystem": "^0.1" },
 *         "blocks": {                        // optional, block types the theme draws
 *             "price_table": {
 *                 "label": "Price table",
 *                 "description": "Two prices beside each other.",
 *                 "values": {
 *                     "title": { "label": "Title", "type": "text", "required": true },
 *                     "link": { "label": "Link", "type": "url", "settings": { "own_site": true } }
 *                 }
 *             }
 *         }
 *     }
 *
 * A mistake in a block leaves that block out and keeps the theme. Only the
 * shape is checked here, and the website module checks the types and settings.
 */
final class ThemeManifest
{
    public const FILE = 'theme.json';

    /** Most block types one theme can bring, so the list of blocks stays readable. */
    private const MOST_BLOCKS = 20;

    /** Most values one block can hold. */
    private const MOST_VALUES = 20;

    /** The name of a block or of a value, which goes into stored blocks and file names. */
    private const NAME = '/\A[a-z][a-z0-9_]{0,31}\z/';

    /**
     * @param  array<string, array{label: string, description: string, values: array<string, array{label: string, type: string, required: bool, settings: array<string, mixed>, help: string|null}>}>  $blocks
     * @param  array<string, string>  $blockProblems  Why a block is left out, by its name. An empty name stands for the list.
     */
    private function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly string $description,
        public readonly string $author,
        public readonly string $requires,
        public readonly array $blocks = [],
        public readonly array $blockProblems = [],
    ) {}

    /**
     * Reads the manifest in $directory.
     *
     * @throws InvalidThemeManifest
     */
    public static function load(string $directory): self
    {
        $file = $directory.DIRECTORY_SEPARATOR.self::FILE;

        if (! is_file($file)) {
            throw new InvalidThemeManifest('The theme has no '.self::FILE.'.');
        }

        return self::fromJson((string) file_get_contents($file));
    }

    /**
     * Whether a folder in the themes folder is named as a theme is, since
     * the name goes into URLs and the database.
     */
    public static function isFolderName(string $name): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $name) === 1 && strlen($name) <= 64;
    }

    /**
     * @throws InvalidThemeManifest
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidThemeManifest(self::FILE." isn't valid JSON: {$e->getMessage()}.");
        }

        if (! is_array($data)) {
            throw new InvalidThemeManifest(self::FILE.' must be a JSON object.');
        }

        $name = self::string($data, 'name');
        $version = self::string($data, 'version');
        $requires = is_array($data['requires'] ?? null) ? ($data['requires']['starsystem'] ?? null) : null;

        if (mb_strlen($name) > 100) {
            throw new InvalidThemeManifest('"name" can be up to 100 characters.');
        }

        if (! VersionConstraint::isVersion($version)) {
            throw new InvalidThemeManifest('"version" must be a version like 1.2.3.');
        }

        if (! is_string($requires) || ! VersionConstraint::isValid($requires)) {
            throw new InvalidThemeManifest('"requires.starsystem" must be a version constraint like "^0.1".');
        }

        [$blocks, $blockProblems] = self::blocks($data['blocks'] ?? []);

        return new self(
            name: $name,
            version: $version,
            description: is_string($data['description'] ?? null) ? trim($data['description']) : '',
            author: is_string($data['author'] ?? null) ? trim($data['author']) : '',
            requires: $requires,
            blocks: $blocks,
            blockProblems: $blockProblems,
        );
    }

    /**
     * @return array{array<string, array{label: string, description: string, values: array<string, array{label: string, type: string, required: bool, settings: array<string, mixed>, help: string|null}>}>, array<string, string>}
     */
    private static function blocks(mixed $declared): array
    {
        if (! is_array($declared) || ($declared !== [] && array_is_list($declared))) {
            return [[], ['' => '"blocks" must be an object of blocks by name.']];
        }

        $blocks = [];
        $problems = [];
        $position = 0;

        foreach ($declared as $name => $block) {
            try {
                if (++$position > self::MOST_BLOCKS) {
                    throw new InvalidThemeManifest('A theme can bring up to '.self::MOST_BLOCKS.' blocks.');
                }

                $blocks[(string) $name] = self::block((string) $name, $block);
            } catch (InvalidThemeManifest $e) {
                $problems[(string) $name] = $e->getMessage();
            }
        }

        return [$blocks, $problems];
    }

    /**
     * @return array{label: string, description: string, values: array<string, array{label: string, type: string, required: bool, settings: array<string, mixed>, help: string|null}>}
     *
     * @throws InvalidThemeManifest
     */
    private static function block(string $name, mixed $block): array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidThemeManifest('A block\'s name must be lowercase letters, digits and underscores, like "price_table".');
        }

        if (! is_array($block)) {
            throw new InvalidThemeManifest('A block must be an object.');
        }

        $label = self::words($block['label'] ?? null, 60);
        $description = self::words($block['description'] ?? '', 200, optional: true);
        $values = $block['values'] ?? null;

        if ($label === null) {
            throw new InvalidThemeManifest('A block needs a "label" of up to 60 characters.');
        }

        if ($description === null) {
            throw new InvalidThemeManifest('"description" can be up to 200 characters.');
        }

        if (! is_array($values) || $values === [] || array_is_list($values) || count($values) > self::MOST_VALUES) {
            throw new InvalidThemeManifest('A block needs "values", an object of 1 to '.self::MOST_VALUES.' values.');
        }

        $read = [];

        foreach ($values as $key => $value) {
            $read[(string) $key] = self::value((string) $key, $value);
        }

        return ['label' => $label, 'description' => $description, 'values' => $read];
    }

    /**
     * @return array{label: string, type: string, required: bool, settings: array<string, mixed>, help: string|null}
     *
     * @throws InvalidThemeManifest
     */
    private static function value(string $key, mixed $value): array
    {
        if (preg_match(self::NAME, $key) !== 1) {
            throw new InvalidThemeManifest("A value's name must be lowercase letters, digits and underscores, like \"title\", and \"{$key}\" isn't.");
        }

        $value = is_array($value) ? $value : [];
        $label = self::words($value['label'] ?? null, 60);
        $type = $value['type'] ?? null;
        $required = $value['required'] ?? false;
        $settings = $value['settings'] ?? [];
        $help = self::words($value['help'] ?? '', 200, optional: true);

        if ($label === null) {
            throw new InvalidThemeManifest("The value \"{$key}\" needs a \"label\" of up to 60 characters.");
        }

        if (! is_string($type) || $type === '') {
            throw new InvalidThemeManifest("The value \"{$key}\" needs a \"type\", such as \"text\".");
        }

        if (! is_bool($required)) {
            throw new InvalidThemeManifest("\"required\" of the value \"{$key}\" must be true or false.");
        }

        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new InvalidThemeManifest("\"settings\" of the value \"{$key}\" must be an object.");
        }

        if ($help === null) {
            throw new InvalidThemeManifest("\"help\" of the value \"{$key}\" can be up to 200 characters.");
        }

        return ['label' => $label, 'type' => $type, 'required' => $required, 'settings' => $settings, 'help' => $help === '' ? null : $help];
    }

    /**
     * A trimmed text of at most $most characters, or null when it isn't one.
     */
    private static function words(mixed $text, int $most, bool $optional = false): ?string
    {
        $text = is_string($text) ? trim($text) : null;

        return $text === null || mb_strlen($text) > $most || (! $optional && $text === '') ? null : $text;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidThemeManifest("\"{$key}\" is missing from ".self::FILE.'.');
        }

        return trim($value);
    }
}
