<?php

namespace Modules\Frontend\Blocks;

use App\Blocks\BlockField;
use App\Blocks\BlockTypeRegistry;
use App\Blocks\BringsBlocks;
use App\Schema\FieldTypes\FieldTypeRegistry;
use InvalidArgumentException;
use Modules\Frontend\Theme;
use Modules\Frontend\ThemeManager;

/**
 * The block types of every installed theme. A block that can't work is left
 * out, with the reason for the Website page, and the theme stays usable.
 */
final class ThemeBlocks implements BringsBlocks
{
    public function __construct(
        private readonly ThemeManager $themes,
        private readonly FieldTypeRegistry $types,
    ) {}

    public function blocks(): iterable
    {
        foreach ($this->themes->installed() as $theme) {
            foreach ($this->read($theme)[0] as $block) {
                yield $block;
            }
        }
    }

    /**
     * Why each block of the theme that is left out can't work, by its name in
     * theme.json. An empty name stands for the list as a whole.
     *
     * @return array<string, string>
     */
    public function problems(Theme $theme): array
    {
        return $this->read($theme)[1];
    }

    /**
     * @return array{list<ThemeBlock>, array<string, string>}
     */
    private function read(Theme $theme): array
    {
        $blocks = [];
        $problems = $theme->manifest->blockProblems;

        foreach ($theme->manifest->blocks as $name => $declared) {
            try {
                $blocks[] = $this->block($theme, $name, $declared);
            } catch (InvalidArgumentException $e) {
                $problems[$name] = $e->getMessage();
            }
        }

        return [$blocks, $problems];
    }

    /**
     * @param  array{label: string, description: string, values: array<string, array{label: string, type: string, required: bool, settings: array<string, mixed>, help: string|null}>}  $declared
     *
     * @throws InvalidArgumentException
     */
    private function block(Theme $theme, string $name, array $declared): ThemeBlock
    {
        // The two would share views/blocks/{name}.blade.php.
        if (isset(BlockTypeRegistry::core()[$name])) {
            throw new InvalidArgumentException("The name \"{$name}\" is taken by a block of StarSystem, which views/blocks/{$name}.blade.php draws.");
        }

        $file = $theme->templatePath('blocks.'.$name) ?? throw new InvalidArgumentException("The theme has no views/blocks/{$name}.blade.php.");
        $values = [];

        foreach ($declared['values'] as $key => $value) {
            $values[] = $this->value($key, $value);
        }

        $block = new ThemeBlock($theme->name, $name, $declared['label'], $declared['description'], $values, $file);

        if (strlen($block->key()) > 100) {
            throw new InvalidArgumentException('The names of the theme\'s folder and of the block are too long together. Shorten one of them.');
        }

        return $block;
    }

    /**
     * @param  array{label: string, type: string, required: bool, settings: array<string, mixed>, help: string|null}  $value
     *
     * @throws InvalidArgumentException
     */
    private function value(string $key, array $value): BlockField
    {
        ['type' => $type, 'settings' => $settings] = $value;

        if (! in_array($type, BlockField::TYPES, true)) {
            throw new InvalidArgumentException("The value \"{$key}\" has the type \"{$type}\", which a block can't use.");
        }

        $fieldType = $this->types->get($type);
        $resolved = $fieldType->resolveSettings($settings);
        $unknown = array_keys(array_diff_key($settings, $resolved));

        if ($unknown !== []) {
            throw new InvalidArgumentException("The value \"{$key}\" has a setting \"{$unknown[0]}\", which its type doesn't take.");
        }

        $errors = $fieldType->settingErrors($resolved);

        if ($errors !== []) {
            throw new InvalidArgumentException("The value \"{$key}\" has a wrong setting. {$errors[0]}");
        }

        return new BlockField($key, $value['label'], $type, $value['required'], $settings, $value['help']);
    }
}
