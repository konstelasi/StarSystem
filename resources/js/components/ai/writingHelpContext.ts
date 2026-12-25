import { inject, provide } from 'vue';
import type { InjectionKey } from 'vue';

const key: InjectionKey<number | null> = Symbol('writing-help');

/**
 * Called by the entry pages, with the model their form belongs to, and with
 * null by a part of a form whose values the server can't find by field.
 */
export function provideWritingHelp(modelId: number | null) {
    provide(key, modelId);
}

/**
 * The model of the entry form this field sits in, or null anywhere else,
 * such as the model builder's preview, where nothing typed is kept.
 */
export function useWritingHelpModel(): number | null {
    return inject(key, null);
}
