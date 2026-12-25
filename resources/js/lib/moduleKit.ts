import { Head, useForm } from '@inertiajs/vue3';
import type { Component } from 'vue';
import * as kit from '@/module-kit';
import { UI_NAMES, UI_VERSION } from '@/module-kit/names';
// Sets window.StarSystem.Vue, which a module's script reads too.
import '@/lib/hooks';

export type ModuleUi = Record<(typeof UI_NAMES)[number], Component>;

/**
 * Puts the UI contract on `window.StarSystem`. A module's script reads it as
 * it first runs, so call this before importing one.
 */
export function installModuleKit(): void {
    const ui = Object.fromEntries(
        UI_NAMES.map((name) => [name, kit[name]]),
    ) as unknown as ModuleUi;

    window.StarSystem = {
        ...window.StarSystem!,
        ui,
        inertia: { Head, useForm },
        uiVersion: UI_VERSION,
    };
}
