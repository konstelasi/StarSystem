<?php

namespace App\Blocks;

use App\Models\SchemaField;
use InvalidArgumentException;

/**
 * One value of a block type. It uses a field type of the core, so it is
 * checked and stored as a field of a model is.
 */
final readonly class BlockField
{
    public const TYPES = ['text', 'textarea', 'rich_text', 'url', 'number', 'select', 'checkbox', 'file'];

    /**
     * @param  array<string, mixed>  $settings  As a field of that type takes them.
     * @param  string|null  $linkText  The key of the value that holds a link's words.
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $type,
        public bool $required = false,
        public array $settings = [],
        public ?string $help = null,
        public ?string $linkText = null,
    ) {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("A block can't hold a value of the type [{$type}].");
        }

        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $key) !== 1) {
            throw new InvalidArgumentException("[{$key}] can't be the key of a block's value.");
        }

        // A list of choices has no input in a block and no place in a summary.
        if ($type === 'select' && ($settings['multiple'] ?? false)) {
            throw new InvalidArgumentException('A dropdown in a block takes one choice.');
        }
    }

    /**
     * The value as a field of its own, which the code for fields takes. It is
     * never saved.
     */
    public function field(): SchemaField
    {
        return (new SchemaField)->forceFill([
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'helper' => $this->help,
            'required' => $this->required,
            'settings' => $this->settings,
            'filterable' => false,
        ]);
    }

    /**
     * @return array{key: string, label: string, type: string, helper: string|null, required: bool, settings: array<string, mixed>|object, link_text: string|null}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'helper' => $this->help,
            'required' => $this->required,
            // An empty object, not an empty list, once it is JSON.
            'settings' => $this->settings === [] ? (object) [] : $this->settings,
            'link_text' => $this->linkText,
        ];
    }
}
