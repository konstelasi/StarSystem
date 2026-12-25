<?php

namespace App\Hooks;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * A place where modules add objects of one type that core then asks, such as
 * the checks an entry passes before it is saved. A module adds a class from
 * its provider:
 *
 *     $this->app->make(EntryChecks::class)->add('shop.stock', StockCheck::class);
 *
 * A name that isn't a class of the right type is refused there and then, so a
 * misspelt one is never silently ignored. The class is built the first time
 * core needs it, not while the app boots.
 *
 * What is added is kept in the hook registry, which remembers the module that
 * added it and drops it when that module fails.
 *
 * @template T of object
 */
abstract class ExtensionPoint
{
    public function __construct(
        private readonly HookRegistry $hooks,
        private readonly Container $container,
    ) {}

    /**
     * The type everything added here has.
     *
     * @return class-string<T>
     */
    abstract protected function type(): string;

    /**
     * Lower priorities run first. Adding under a key that is taken replaces
     * what was there, so a module starts its keys with its slug.
     *
     * @param  T|class-string<T>  $extension
     */
    public function add(string $key, object|string $extension, int $priority = 10): void
    {
        if (! is_a($extension, $this->type(), true)) {
            $given = is_object($extension) ? $extension::class : $extension;

            throw new InvalidArgumentException("[{$key}] can't be added, because {$given} isn't a class that implements {$this->type()}.");
        }

        $this->hooks->addFilter(static::class, fn (array $added) => [...$added, $key => $extension], $priority);
    }

    /**
     * Everything added, in the order it runs.
     *
     * @return array<string, T>
     */
    protected function added(): array
    {
        /** @var array<string, T|class-string<T>> $added */
        $added = $this->hooks->applyFilters(static::class, []);

        return array_map(fn (object|string $extension) => is_string($extension) ? $this->container->make($extension) : $extension, $added);
    }
}
