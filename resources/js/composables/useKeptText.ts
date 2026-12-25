import { useEventListener } from '@vueuse/core';
import {
    computed,
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    watch,
} from 'vue';
import type { Ref } from 'vue';
import { clearedSince, forgetOld, keep, kept } from '@/lib/keptText';
import type { KeptText } from '@/lib/keptText';

/** How long after a change the text is kept. */
const WAIT_MS = 1000;

export type Keeping = {
    /** Where the text is kept, from keptKey(). */
    key: string;
    /** What a save sends beside the fields, so it is kept with them. */
    extra?: () => Record<string, unknown>;
};

type Form = {
    fields: { key: string; type: string }[];
    values: Ref<Record<string, unknown>>;
    /** The values as they are when nobody has typed anything. */
    untouched: Ref<Record<string, unknown>>;
    version: Ref<number | undefined>;
    /** A field this person may not change. */
    locked: string | null;
};

const same = (one: unknown, other: unknown) =>
    JSON.stringify(one) === JSON.stringify(other);

const newId = () => Math.random().toString(36).slice(2);

/**
 * Keeps what a form holds and the server doesn't, and offers what earlier
 * visits left. Without `keeping` it does nothing.
 *
 * Text is removed only when somebody answers about it, or the entry holds it.
 * A form writes and removes only its own text and the one just answered, so
 * what another tab keeps for the same place stays as it is. Once somebody has
 * signed out it leaves the store alone, and the key names the account.
 */
export function useKeptText(keeping: Keeping | undefined, form: Form) {
    const openedAt = Date.now();
    /** This visit's own text in the store. */
    const visit = newId();
    // What nobody has answered about, in the order it is asked.
    let waiting: KeptText[] = [];
    const found = shallowRef<KeptText | null>(null);
    const more = shallowRef(false);
    let timer: ReturnType<typeof setTimeout> | null = null;
    let stopped = false;

    function changed(): KeptText['fields'] {
        return Object.fromEntries(
            form.fields
                .filter(
                    ({ key }) =>
                        !same(
                            form.values.value[key],
                            form.untouched.value[key],
                        ),
                )
                .map(({ key, type }) => [
                    key,
                    { type, value: form.values.value[key] },
                ]),
        );
    }

    function cancel() {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    /** What is typed now, or null when nothing is. */
    function typed(): KeptText | null {
        const fields = changed();

        return Object.keys(fields).length === 0
            ? null
            : {
                  id: visit,
                  at: Date.now(),
                  version: form.version.value ?? null,
                  fields,
                  extra: keeping?.extra?.() ?? {},
              };
    }

    /**
     * Writes this visit's text, or removes it, and drops the ones in `gone`.
     * It is one write, so a full store keeps what it had.
     */
    function rewrite(own: KeptText | null, gone: string[] = []) {
        if (keeping === undefined || clearedSince(openedAt)) {
            return;
        }

        const others = kept(keeping.key).filter(
            ({ id }) => id !== visit && !gone.includes(id),
        );

        keep(keeping.key, own === null ? others : [own, ...others]);
    }

    function write() {
        cancel();

        if (!stopped) {
            rewrite(typed());
        }
    }

    function flush() {
        if (timer !== null) {
            write();
        }
    }

    /** Removes what this form kept, once it is saved or given up. */
    function dropOwn() {
        cancel();
        rewrite(null);
    }

    /**
     * The fields of an earlier visit that can still go in: the model has them
     * with the same type, this person may change them, and they differ.
     */
    function usable(text: KeptText): KeptText['fields'] {
        return Object.fromEntries(
            Object.entries(text.fields).filter(
                ([key, { type, value }]) =>
                    key !== form.locked &&
                    form.fields.some(
                        (field) => field.key === key && field.type === type,
                    ) &&
                    !same(form.values.value[key], value),
            ),
        );
    }

    /** Asks about the first waiting text that has something to put back. */
    function ask() {
        const open = waiting.filter(
            (text) => Object.keys(usable(text)).length > 0,
        );
        const [text] = open;

        found.value =
            text === undefined ? null : { ...text, fields: usable(text) };
        more.value = open.length > 1;
    }

    /** Takes the text asked about off the list, and gives its id. */
    function answered(): string[] {
        const id = found.value?.id;

        waiting = waiting.filter((text) => text.id !== id);

        return id === undefined ? [] : [id];
    }

    if (keeping !== undefined) {
        forgetOld();

        // Read before anything can be written over it. What the entry holds
        // by now, or has no field for, goes.
        const texts = kept(keeping.key);

        waiting = texts.filter((text) => Object.keys(usable(text)).length > 0);
        rewrite(
            null,
            texts.filter((text) => !waiting.includes(text)).map(({ id }) => id),
        );
        ask();

        watch(
            () => JSON.stringify(changed()),
            (now) => {
                if (stopped) {
                    return;
                }

                if (now !== '{}') {
                    timer ??= setTimeout(write, WAIT_MS);

                    return;
                }

                dropOwn();
            },
        );

        // A phone may drop a tab it has put away without another word.
        useEventListener(window, 'pagehide', flush);
        useEventListener(document, 'visibilitychange', flush);

        if (getCurrentScope()) {
            onScopeDispose(flush);
        }
    }

    /** Fills the form with the text, and says which fields and what else. */
    function putBack() {
        const text = found.value;

        if (text === null) {
            return { keys: [], extra: {} };
        }

        const fields = usable(text);

        for (const [key, { value }] of Object.entries(fields)) {
            form.values.value[key] = value;
        }

        // The form holds it now, so it is this visit's own text.
        cancel();
        rewrite(typed(), answered());
        ask();

        return { keys: Object.keys(fields), extra: text.extra };
    }

    /** Removes the text asked about. What is typed now is still kept. */
    function discard() {
        cancel();
        rewrite(typed(), answered());
        ask();
    }

    /** Leaves the store as it is from here on. */
    function stop() {
        stopped = true;
        cancel();
    }

    return {
        found,
        more,
        write,
        putBack,
        discard,
        saved: dropOwn,
        // The person chose to leave, so what they typed goes.
        left: dropOwn,
        stop,
    };
}
