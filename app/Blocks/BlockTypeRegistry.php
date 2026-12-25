<?php

namespace App\Blocks;

use App\Blocks\Core\GalleryBlock;
use App\Blocks\Core\HeroBlock;
use App\Blocks\Core\PictureBlock;
use App\Blocks\Core\PictureTextBlock;
use App\Blocks\Core\QuestionBlock;
use App\Blocks\Core\QuoteBlock;
use App\Blocks\Core\TextBlock;
use App\Models\Site;
use App\Modules\SafeMode;
use Throwable;

/**
 * Every kind of block, in the order an editor is offered them, StarSystem's
 * own first and then those of modules.
 */
final class BlockTypeRegistry
{
    /** @var array<string, BlockType> */
    private array $types = [];

    /** @var array<string, string> The slug of the module a type comes from, by the type's key. */
    private array $modules = [];

    public static function withCoreTypes(): self
    {
        $registry = new self;
        $registry->types = self::core();

        foreach (app(BlockTypes::class)->types() as $key => ['type' => $type, 'module' => $module]) {
            $registry->types[$key] = $type;

            if ($module !== null) {
                $registry->modules[$key] = $module;
            }
        }

        return $registry;
    }

    /**
     * StarSystem's own types alone, for code that runs while the registry is
     * being made.
     *
     * @return array<string, BlockType>
     */
    public static function core(): array
    {
        $types = [];

        foreach ([new HeroBlock, new TextBlock, new PictureBlock, new PictureTextBlock, new GalleryBlock, new QuoteBlock, new QuestionBlock] as $type) {
            $types[$type->key()] = $type;
        }

        return $types;
    }

    public function find(string $key): ?BlockType
    {
        return $this->types[$key] ?? null;
    }

    /**
     * @return array<string, BlockType>
     */
    public function all(): array
    {
        return $this->types;
    }

    /**
     * The slug of the module the type comes from, or null for StarSystem's own
     * and for a key nothing defines.
     */
    public function module(string $key): ?string
    {
        return $this->modules[$key] ?? null;
    }

    /**
     * The types an editor of the site may add a block of.
     *
     * @return array<string, BlockType>
     */
    public function offered(Site $site): array
    {
        return array_filter($this->types, fn (string $key) => $this->isOffered($key, $site), ARRAY_FILTER_USE_KEY);
    }

    /**
     * A module's type that fails to say is not offered, and the failure is
     * noted against the module.
     */
    public function isOffered(string $key, Site $site): bool
    {
        $type = $this->types[$key] ?? null;

        if ($type === null) {
            return false;
        }

        try {
            return $type->offered($site);
        } catch (Throwable $e) {
            $module = $this->modules[$key] ?? throw $e;

            app(SafeMode::class)->note($module, "Its block type {$key} failed: ".SafeMode::describe($e), $e);

            return false;
        }
    }

    /**
     * Every type as the entry form reads it. One that isn't offered is still
     * there, so that a block of it can be edited.
     *
     * @return list<array<string, mixed>>
     */
    public function forForm(Site $site): array
    {
        $types = [];

        foreach ($this->types as $key => $type) {
            $types[] = [...$type->toArray(), 'offered' => $this->isOffered($key, $site)];
        }

        return $types;
    }
}
