<?php

namespace App\Hooks;

use App\Modules\Manifest;
use InvalidArgumentException;

/**
 * What has been attached to the extension points, each under a key that
 * nothing else in the same point may take.
 *
 * Every entry remembers the module that added it (see asOwner()), so a module
 * that fails while loading can have all of it dropped.
 */
class HookRegistry
{
    private ?Owner $owner = null;

    /** @var array<class-string|string, array<string, Added>> Attached classes, by extension point and then by key. */
    private array $extensions = [];

    /**
     * Runs $callback with everything it adds attributed to $owner, a module.
     * The module loader wraps each module's provider in this.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function asOwner(Owner $owner, callable $callback): mixed
    {
        $previous = $this->owner;
        $this->owner = $owner;

        try {
            return $callback();
        } finally {
            $this->owner = $previous;
        }
    }

    /**
     * The module that is loading, or null while StarSystem adds its own.
     */
    public function owner(): ?Owner
    {
        return $this->owner;
    }

    /**
     * Attaches a class or an object to an extension point. A module's key
     * starts with its slug, so two modules can't meet on one key.
     *
     * @throws InvalidArgumentException when the key is taken or a module's key doesn't start with its slug
     */
    public function extend(string $point, string $key, object|string $extension, int $order = 10): void
    {
        $taken = $this->extensions[$point][$key] ?? null;

        if ($taken !== null) {
            $by = $taken->owner->name ?? 'StarSystem';

            throw new InvalidArgumentException("[{$key}] is already taken by {$by}.");
        }

        $slug = $this->owner?->slug;

        if ($slug !== null && preg_match('/^'.preg_quote($slug, '/').'\.[a-z][a-z0-9_]*$/D', $key) !== 1) {
            throw new InvalidArgumentException("[{$key}] must start with \"{$slug}.\", as in \"{$slug}.check\".");
        }

        $this->extensions[$point][$key] = new Added($key, $this->owner, $extension, $order);
    }

    /**
     * What is attached to an extension point, lower numbers first and then in
     * the order it was added.
     *
     * @return list<Added>
     */
    public function extensions(string $point): array
    {
        $added = array_values($this->extensions[$point] ?? []);

        usort($added, fn (Added $a, Added $b) => $a->order <=> $b->order);

        return $added;
    }

    /**
     * Refuses a module that attaches somewhere its module.json doesn't say,
     * so what the owner reads there is true. StarSystem needs no listing.
     *
     * @param  string  $point  The name in the manifest, such as "entry_check".
     *
     * @throws InvalidArgumentException
     */
    public function requirePoint(string $point): void
    {
        if (! in_array($point, Manifest::POINTS, true)) {
            throw new InvalidArgumentException("There is no extension point [{$point}].");
        }

        if ($this->owner !== null && ! in_array($point, $this->owner->points, true)) {
            throw new InvalidArgumentException("{$this->owner->name} attaches to {$point}, which its module.json doesn't list under \"points\".");
        }
    }

    /**
     * Drops everything a module added, e.g. when it fails to boot and is
     * switched off for the rest of the request.
     */
    public function removeOwnedBy(string $slug): void
    {
        foreach ($this->extensions as $point => $added) {
            $this->extensions[$point] = array_filter($added, fn (Added $one) => $one->owner?->slug !== $slug);
        }
    }
}
