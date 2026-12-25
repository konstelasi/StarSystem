import { inject, provide, reactive, shallowRef } from 'vue';
import type { InjectionKey, Ref, ShallowRef } from 'vue';
import type { StoredFile } from '@/types/files';
import type { LinkLabel } from '@/types/schema';

export type EntryFormContext = {
    /**
     * How the server named each entry the form links to, by relation field
     * key and then entry id as a string. By field, since two fields linking
     * to one model can name its entries by different fields. Ids the person
     * picks in this session aren't in it.
     */
    links: Ref<Record<string, Record<string, LinkLabel>>>;
    /** What a refused save said about parts of a field, such as one block. */
    errorsInside: Ref<Record<string, Record<string, string>>>;
    /**
     * The messages about a field's parts that already took the cursor there,
     * so a field built again when its tab reopens leaves the cursor alone.
     */
    focusedInside: ShallowRef<object | null>;
    /** The field the form takes the person to after a refused save. */
    firstError: Ref<string | null>;
    /** The names of the files the entry already points at, by uuid. */
    files: Ref<Record<string, string>>;
    /**
     * The files the person chose in this session, by uuid. Held here, so that
     * a field built again when its tab reopens can still name them.
     */
    picked: Map<string, StoredFile>;
    /**
     * A block the form was asked to show, by the key of the field that holds
     * it. That field takes it, also when its tab is only now being opened.
     */
    wanted: ShallowRef<{ field: string; block: string } | null>;
};

export const entryFormKey: InjectionKey<EntryFormContext> =
    Symbol('entry-form');

export function provideEntryForm(
    context: Omit<EntryFormContext, 'picked' | 'wanted' | 'focusedInside'>,
) {
    const wanted: EntryFormContext['wanted'] = shallowRef(null);
    provide(entryFormKey, {
        ...context,
        picked: reactive(new Map()),
        wanted,
        focusedInside: shallowRef(null),
    });

    return wanted;
}

/**
 * The context of the entry form this field sits in, or null anywhere else,
 * such as the model builder's preview, which has no entry to name.
 */
export function useEntryFormContext(): EntryFormContext | null {
    return inject<EntryFormContext | null>(entryFormKey, null);
}
