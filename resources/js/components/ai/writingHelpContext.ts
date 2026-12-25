import { inject, provide } from 'vue';
import type { InjectionKey } from 'vue';

export type WritingHelpContext = {
    model: number;
    /** The blocks field, by uuid, and the block's type for a text inside a block. */
    inside: { field: string; block: string } | null;
};

const key: InjectionKey<WritingHelpContext | null> = Symbol('writing-help');

/** Called by the entry pages, with the model their form belongs to. */
export function provideWritingHelp(modelId: number) {
    provide(key, { model: modelId, inside: null });
}

/**
 * Called around the inputs of one block, whose values the server finds by the
 * blocks field and the block's type and not by a field of their own.
 */
export function provideWritingHelpInBlock(field: string, block: string) {
    const around = inject(key, null);

    provide(key, around && { model: around.model, inside: { field, block } });
}

/**
 * The entry form this field sits in, or null anywhere else, such as the model
 * builder's preview, where nothing typed is kept.
 */
export function useWritingHelp(): WritingHelpContext | null {
    return inject(key, null);
}
