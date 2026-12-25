<?php

namespace App\Hooks;

use App\Modules\SafeMode;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Throwable;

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
     * The point's name under "points" in a module.json.
     */
    abstract protected function point(): string;

    /**
     * Lower numbers run first.
     *
     * @param  T|class-string<T>  $extension
     *
     * @throws InvalidArgumentException
     */
    public function add(string $key, object|string $extension, int $order = 10): void
    {
        $this->allow($key);

        if (! is_a($extension, $this->type(), true)) {
            $given = is_object($extension) ? $extension::class : $extension;

            throw new InvalidArgumentException("[{$key}] can't be added, because {$given} isn't a class that implements {$this->type()}.");
        }

        $this->hooks->extend(static::class, $key, $extension, $order);
    }

    /**
     * Refuses a module whose module.json doesn't say it adds this.
     *
     * @throws InvalidArgumentException
     */
    protected function allow(string $key): void
    {
        $this->hooks->requirePoint($this->point());
    }

    /**
     * The module that is loading, or null while StarSystem adds its own.
     */
    protected function owner(): ?Owner
    {
        return $this->hooks->owner();
    }

    /**
     * Everything added, in the order it runs.
     *
     * @return list<Added>
     */
    protected function added(): array
    {
        return $this->hooks->extensions(static::class);
    }

    /**
     * The object to ask. Call it where a failure of one module is caught,
     * since a constructor can throw too.
     *
     * @return T
     */
    protected function build(Added $added): object
    {
        /** @var T */
        return is_string($added->extension) ? $this->container->make($added->extension) : $added->extension;
    }

    /**
     * Notes what a module's extension threw and gives the module's name. The
     * module stays on. What StarSystem's own throws is let through.
     *
     * @param  string  $what  What failed, such as "Its entry check failed".
     *
     * @throws Throwable
     */
    protected function blame(Added $added, string $what, Throwable $e): string
    {
        if ($added->owner === null) {
            throw $e;
        }

        $this->container->make(SafeMode::class)->note($added->owner->slug, "{$what}: ".SafeMode::describe($e), $e);

        return $added->owner->name;
    }
}
