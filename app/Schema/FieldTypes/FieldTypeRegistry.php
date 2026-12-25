<?php

namespace App\Schema\FieldTypes;

use App\Modules\ModuleLoader;
use App\Modules\SafeMode;
use App\Schema\FieldTypes\Core\BlocksType;
use App\Schema\FieldTypes\Core\CheckboxesType;
use App\Schema\FieldTypes\Core\CheckboxType;
use App\Schema\FieldTypes\Core\CodeType;
use App\Schema\FieldTypes\Core\ColorType;
use App\Schema\FieldTypes\Core\DatetimeType;
use App\Schema\FieldTypes\Core\EmailType;
use App\Schema\FieldTypes\Core\FileType;
use App\Schema\FieldTypes\Core\HiddenType;
use App\Schema\FieldTypes\Core\NumberType;
use App\Schema\FieldTypes\Core\RadioType;
use App\Schema\FieldTypes\Core\RangeType;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\FieldTypes\Core\RichTextType;
use App\Schema\FieldTypes\Core\SelectType;
use App\Schema\FieldTypes\Core\TextareaType;
use App\Schema\FieldTypes\Core\TextType;
use App\Schema\FieldTypes\Core\UrlType;
use InvalidArgumentException;
use Throwable;

/**
 * Every field type the builder offers, in palette order. A singleton, built
 * after modules boot, so it holds the types they added to FieldTypes.
 */
class FieldTypeRegistry
{
    /**
     * Held for a type that arrives later, a repeater of nested fields.
     * Nothing else may take the key in the meantime.
     */
    public const RESERVED = ['repeater'];

    /** @var array<string, FieldType> */
    private array $types = [];

    /** @var array<string, string> The slug of the module each added type comes from, by key. */
    private array $modules = [];

    public static function withCoreTypes(): self
    {
        $registry = new self;

        foreach ([
            new TextType, new TextareaType, new RichTextType, new BlocksType, new EmailType, new UrlType,
            new NumberType, new RangeType,
            new SelectType, new RadioType, new CheckboxType, new CheckboxesType,
            new DatetimeType,
            new FileType, new RelationType,
            new ColorType, new CodeType, new HiddenType,
        ] as $type) {
            $registry->register($type);
        }

        $registry->collectModuleTypes();

        return $registry;
    }

    /**
     * A module's key starts with its slug and a dot, so it can't collide
     * with a type of StarSystem's own.
     */
    private function collectModuleTypes(): void
    {
        foreach (app(FieldTypes::class)->types() as $key => ['type' => $type, 'module' => $module]) {
            if (isset($this->types[$key]) || in_array($key, self::RESERVED, true)) {
                continue;
            }

            $this->types[$key] = $type;

            if ($module !== null) {
                $this->modules[$key] = $module;
            }
        }
    }

    /**
     * The script and export of each module type's form component, by key, as
     * the admin loads them.
     *
     * @return array<string, array{src: string, component: string}>
     */
    public function components(): array
    {
        $loaded = app(ModuleLoader::class)->loaded();
        $components = [];

        foreach ($this->modules as $key => $slug) {
            $manifest = $loaded[$slug] ?? null;
            $type = $this->types[$key];

            if ($manifest !== null) {
                $components[$key] = ['src' => $manifest->assetUrl((string) $type->script()), 'component' => (string) $type->component()];
            }
        }

        return $components;
    }

    /**
     * A value of a module's type as plain text, or null for any other type.
     * A type that throws is noted against its module and shows nothing.
     *
     * @param  array<array-key, mixed>|null  $settings  As stored on the field.
     */
    public function moduleText(string $key, mixed $value, ?array $settings): ?string
    {
        $slug = $this->modules[$key] ?? null;

        if ($slug === null || $value === null) {
            return null;
        }

        try {
            return $this->types[$key]->text($value, $this->types[$key]->resolveSettings($settings ?? []));
        } catch (Throwable $e) {
            app(SafeMode::class)->note($slug, "Its field type {$key} failed: ".SafeMode::describe($e), $e);

            return '';
        }
    }

    public function register(FieldType $type): void
    {
        $key = $type->key();

        if (in_array($key, self::RESERVED, true)) {
            throw new InvalidArgumentException("The field type key [{$key}] is reserved.");
        }

        if (isset($this->types[$key])) {
            throw new InvalidArgumentException("A field type [{$key}] is already registered.");
        }

        $this->types[$key] = $type;
    }

    public function has(string $key): bool
    {
        return isset($this->types[$key]);
    }

    public function find(string $key): ?FieldType
    {
        return $this->types[$key] ?? null;
    }

    public function get(string $key): FieldType
    {
        return $this->types[$key] ?? throw new InvalidArgumentException("Unknown field type [{$key}].");
    }

    /**
     * @return array<string, FieldType>
     */
    public function all(): array
    {
        return $this->types;
    }

    /**
     * The builder's FieldTypeDescriptor list.
     *
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_values(array_map(fn (FieldType $type) => $type->toArray(), $this->types));
    }
}
