<?php

namespace App\Blocks;

use App\Models\Site;

/**
 * A kind of block, such as a hero. It describes its values and draws nothing
 * itself. The form and the checks read the description, and a theme has a
 * template for the key.
 *
 * A module adds one through BlockTypes, with a key that starts with its slug
 * and a dot.
 */
abstract class BlockType implements BringsBlocks
{
    final public function blocks(): iterable
    {
        return [$this];
    }

    /**
     * Whether an editor of the site may add a block of this type. A block the
     * site already holds stays as it is either way.
     */
    public function offered(Site $site): bool
    {
        return true;
    }

    /**
     * Whether AI help may propose a block of this type. Answer false when its
     * texts are settings and not words for the page.
     */
    public function suggested(): bool
    {
        return true;
    }

    /**
     * The absolute path of the plain template a module ships, used when the
     * site's theme has none of its own. Null for none.
     */
    public function template(): ?string
    {
        return null;
    }

    abstract public function key(): string;

    abstract public function label(): string;

    /**
     * One sentence, shown where a block is picked.
     */
    abstract public function description(): string;

    /**
     * A lucide icon name.
     */
    abstract public function icon(): string;

    /**
     * The values in the order they are shown and stored.
     *
     * @return list<BlockField>
     */
    abstract public function fields(): array;

    public function value(string $key): ?BlockField
    {
        foreach ($this->fields() as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return array{key: string, label: string, description: string, icon: string, fields: list<array<string, mixed>>}
     */
    final public function toArray(): array
    {
        return [
            'key' => $this->key(),
            'label' => $this->label(),
            'description' => $this->description(),
            'icon' => $this->icon(),
            'fields' => array_map(fn (BlockField $field) => $field->toArray(), $this->fields()),
        ];
    }
}
