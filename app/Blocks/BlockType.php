<?php

namespace App\Blocks;

/**
 * A kind of block, such as a hero. It describes its values and draws nothing
 * itself. The form and the checks read the description, and a theme has a
 * template for the key.
 */
abstract class BlockType
{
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
