<?php

namespace App\Blocks;

use App\Blocks\Core\GalleryBlock;
use App\Blocks\Core\HeroBlock;
use App\Blocks\Core\PictureBlock;
use App\Blocks\Core\PictureTextBlock;
use App\Blocks\Core\QuestionBlock;
use App\Blocks\Core\QuoteBlock;
use App\Blocks\Core\TextBlock;

/**
 * Every kind of block, in the order an editor is offered them.
 */
final class BlockTypeRegistry
{
    /** @var array<string, BlockType> */
    private array $types = [];

    public static function withCoreTypes(): self
    {
        $registry = new self;

        foreach ([new HeroBlock, new TextBlock, new PictureBlock, new PictureTextBlock, new GalleryBlock, new QuoteBlock, new QuestionBlock] as $type) {
            $registry->types[$type->key()] = $type;
        }

        return $registry;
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
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_values(array_map(fn (BlockType $type) => $type->toArray(), $this->types));
    }
}
