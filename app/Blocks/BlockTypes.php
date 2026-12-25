<?php

namespace App\Blocks;

use App\Hooks\Added;
use App\Hooks\ExtensionPoint;
use Throwable;
use UnexpectedValueException;

/**
 * The block types modules add. A module lists "block_type" under "points" in
 * its module.json and adds a class from its provider:
 *
 *     $this->app->make(BlockTypes::class)->add('shop.product', ProductBlock::class);
 *
 * StarSystem's own types are registered in BlockTypeRegistry and don't come
 * through here.
 *
 * @extends ExtensionPoint<BringsBlocks>
 */
final class BlockTypes extends ExtensionPoint
{
    /** A type's key is stored in every block of it, and names its template. */
    private const KEY = '/\A[a-z0-9][a-z0-9._-]{0,99}\z/';

    protected function type(): string
    {
        return BringsBlocks::class;
    }

    protected function point(): string
    {
        return 'block_type';
    }

    /**
     * The types that can be used, by their own keys, each with the slug of its
     * module. One that is broken is left out and noted against its module, so
     * its blocks behave as those of a module that is switched off.
     *
     * @return array<string, array{type: BlockType, module: ?string}>
     */
    public function types(): array
    {
        $types = [];

        foreach ($this->added() as $added) {
            try {
                foreach ($this->build($added)->blocks() as $type) {
                    $key = $added->key;

                    try {
                        $key = $type->key();
                        $this->check($added, $key, isset($types[$key]));

                        // Asked once here, so a type that throws never reaches a page.
                        $type->toArray();
                        $type->template();

                        $types[$key] = ['type' => $type, 'module' => $added->owner?->slug];
                    } catch (Throwable $e) {
                        $this->blame($added, "Its block type {$key} failed", $e);
                    }
                }
            } catch (Throwable $e) {
                $this->blame($added, "Its block type {$added->key} failed", $e);
            }
        }

        return $types;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function check(Added $added, string $key, bool $taken): void
    {
        $slug = $added->owner?->slug;

        if (preg_match(self::KEY, $key) !== 1 || ($slug !== null && ! str_starts_with($key, "{$slug}."))) {
            throw new UnexpectedValueException("Its key() answers \"{$key}\", which has to start with \"{$slug}.\" and hold lowercase letters, digits, dots, hyphens and underscores, up to 100 characters.");
        }

        if ($taken) {
            throw new UnexpectedValueException("The key \"{$key}\" is given twice.");
        }
    }
}
