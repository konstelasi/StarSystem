import { defineAsyncComponent, defineComponent, h } from 'vue';
import type { Component } from 'vue';
import { installModuleKit } from '@/lib/moduleKit';

const components = new Map<string, Component>();

const NotLoaded = defineComponent({
    inheritAttrs: false,
    setup: () => () =>
        h(
            'p',
            { class: 'text-sm text-muted-foreground' },
            'This field could not be loaded. It comes from a module.',
        ),
});

const Nothing = defineComponent({
    inheritAttrs: false,
    setup: () => () => null,
});

/**
 * A component from a module's prebuilt script, by the name it is exported
 * under. A script that can't be loaded shows a sentence in its place, or
 * nothing when `quiet`.
 */
export function moduleComponent(
    src: string,
    name: string,
    quiet = false,
): Component {
    const key = `${quiet}:${name}@${src}`;
    let component = components.get(key);

    if (!component) {
        component = defineAsyncComponent({
            loader: async () => {
                // The script reads window.StarSystem as it first runs.
                installModuleKit();

                const script = (await import(/* @vite-ignore */ src)) as Record<
                    string,
                    Component | undefined
                >;
                const found = script[name];

                if (!found) {
                    throw new Error(`${src} has no export named ${name}.`);
                }

                return found;
            },
            errorComponent: quiet ? Nothing : NotLoaded,
        });
        components.set(key, component);
    }

    return component;
}
