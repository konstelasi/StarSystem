import type { Plugin } from 'vite';
import * as Vue from 'vue';
import { INERTIA_NAMES, UI_NAMES } from './names';

const SOURCES: Record<string, { global: string; names: readonly string[] }> = {
    vue: {
        global: 'window.StarSystem.Vue',
        names: Object.keys(Vue).filter((name) =>
            /^[A-Za-z_$][\w$]*$/.test(name),
        ),
    },
    '@inertiajs/vue3': {
        global: 'window.StarSystem.inertia',
        names: INERTIA_NAMES,
    },
    '@starsystem/ui': { global: 'window.StarSystem.ui', names: UI_NAMES },
};

/**
 * For building the admin pages of a module. Imports of `vue`, Inertia and
 * `@starsystem/ui` read the copies core put on `window.StarSystem`, so a
 * module author imports as usual and the bundle carries no second Vue or
 * Inertia.
 */
export function starsystemModule(): Plugin {
    return {
        name: 'starsystem-module',
        apply: 'build',
        enforce: 'pre',
        // Libraries bundled into the page read this, and a library build
        // leaves it in place.
        config: () => ({
            define: { 'process.env.NODE_ENV': '"production"' },
        }),
        resolveId(id) {
            return Object.hasOwn(SOURCES, id) ? `\0starsystem:${id}` : null;
        },
        load(id) {
            if (!id.startsWith('\0starsystem:')) {
                return null;
            }

            const { global, names } = SOURCES[id.slice('\0starsystem:'.length)];

            return names
                .map((name) => `export const ${name} = ${global}.${name};`)
                .join('\n');
        },
    };
}
