<?php

namespace App\Slots;

use App\Hooks\Added;
use App\Hooks\HookRegistry;
use App\Models\User;
use App\Modules\ModuleLoader;
use App\Modules\ModulePages;
use App\Modules\SafeMode;
use Illuminate\Contracts\Container\Container;
use RuntimeException;
use Throwable;

/**
 * Turns what modules added to a slot into what the page draws.
 */
class SlotRenderer
{
    public function __construct(
        private readonly HookRegistry $hooks,
        private readonly Container $container,
    ) {}

    /**
     * A part that fails is left out and noted against its module, so the page
     * still opens.
     *
     * @return list<array{component: string, props: array<string, mixed>, src: string}>
     */
    public function render(Slot $slot, User $user): array
    {
        $items = [];

        foreach ($this->hooks->extensions($slot::class) as $added) {
            try {
                $item = $this->item($added, $slot, $user);

                if ($item !== null) {
                    $items[] = $item;
                }
            } catch (Throwable $e) {
                $this->container->make(SafeMode::class)->note((string) $added->owner?->slug, 'Its part on an admin page failed: '.SafeMode::describe($e), $e);
            }
        }

        return $items;
    }

    /**
     * @return array{component: string, props: array<string, mixed>, src: string}|null
     */
    private function item(Added $added, Slot $slot, User $user): ?array
    {
        $manifest = $this->container->make(ModuleLoader::class)->loaded()[$added->owner?->slug] ?? null;

        if ($manifest === null) {
            return null;
        }

        if ($manifest->ui < ModulePages::UI_OLDEST || $manifest->ui > ModulePages::UI_CURRENT) {
            throw new RuntimeException("Its scripts were built for version {$manifest->ui} of the UI contract, which this StarSystem doesn't hand over.");
        }

        /** @var SlotPart $part */
        $part = is_string($added->extension) ? $this->container->make($added->extension) : $added->extension;
        $props = $part->props($slot, $user);

        if ($props === null) {
            return null;
        }

        // Data that can't be sent would break the whole page later on.
        json_encode($props, JSON_THROW_ON_ERROR);

        return [
            'component' => "{$manifest->slug}::{$part->component()}",
            'props' => $props,
            'src' => $manifest->assetUrl($part->script()),
        ];
    }
}
