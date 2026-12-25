import * as Inertia from '@inertiajs/vue3';
import * as Vue from 'vue';
import type { Component } from 'vue';
import * as kit from '@/module-kit';
import { UI_NAMES, UI_VERSION } from '@/module-kit/names';

export type ModuleUi = Record<(typeof UI_NAMES)[number], Component>;

declare global {
    interface Window {
        /** What a module's prebuilt script is handed. */
        StarSystem?: {
            Vue: typeof Vue;
            ui: ModuleUi;
            inertia: Pick<typeof Inertia, 'Head' | 'useForm'>;
            uiVersion: number;
        };
    }
}

/**
 * Puts the UI contract on `window.StarSystem`. A module's script reads it as
 * it first runs, so call this before importing one.
 */
export function installModuleKit(): void {
    const ui = Object.fromEntries(
        UI_NAMES.map((name) => [name, kit[name]]),
    ) as unknown as ModuleUi;

    window.StarSystem = {
        Vue,
        ui,
        inertia: { Head: Inertia.Head, useForm: Inertia.useForm },
        uiVersion: UI_VERSION,
    };
}
