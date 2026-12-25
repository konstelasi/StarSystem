import { useEventListener } from '@vueuse/core';
import { getCurrentScope, onScopeDispose, shallowRef, watch } from 'vue';
import type { Ref } from 'vue';
import { clearedSince, forget, forgetOld, keep, kept } from '@/lib/keptText';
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

/**
 * Keeps what a form holds and the server doesn't, and offers what an earlier
 * visit left. Without `keeping` it does nothing.
 */
export function useKeptText(keeping: Keeping | undefined, form: Form) {
    const openedAt = Date.now();
    const found = shallowRef<KeptText | null>(null);
    let timer: ReturnType<typeof setTimeout> | null = null;
    // Whether the store holds what is in this form.
    let wrote = false;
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

    function write() {
        cancel();

        const fields = changed();

        if (
            keeping === undefined ||
            stopped ||
            Object.keys(fields).length === 0 ||
            clearedSince(openedAt)
        ) {
            return;
        }

        keep(keeping.key, {
            at: Date.now(),
            version: form.version.value ?? null,
            fields,
            extra: keeping.extra?.() ?? {},
        });
        wrote = true;
    }

    function flush() {
        if (timer !== null) {
            write();
        }
    }

    function drop() {
        cancel();

        if (keeping !== undefined) {
            forget(keeping.key);
        }

        wrote = false;
    }

    /** Removes what this form kept. Earlier text nobody answered about stays. */
    function dropOwn() {
        drop();

        if (
            keeping !== undefined &&
            found.value !== null &&
            !clearedSince(openedAt)
        ) {
            keep(keeping.key, found.value);
        }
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

    if (keeping !== undefined) {
        forgetOld();

        // Read before anything can be written over it.
        const text = kept(keeping.key);

        if (text !== null) {
            const fields = usable(text);

            if (Object.keys(fields).length > 0) {
                found.value = { ...text, fields };
            } else {
                forget(keeping.key);
            }
        }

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

                cancel();

                if (wrote) {
                    dropOwn();
                }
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

        found.value = null;
        // It is in the store and now in the form.
        wrote = true;

        return { keys: Object.keys(fields), extra: text.extra };
    }

    /** Removes the earlier text. What is typed now is still kept. */
    function discard() {
        found.value = null;
        drop();
        write();
    }

    function saved() {
        dropOwn();
    }

    /** The person chose to leave, so what they typed goes. */
    function left() {
        cancel();

        if (wrote) {
            dropOwn();
        }
    }

    /** Leaves the store as it is from here on. */
    function stop() {
        stopped = true;
        cancel();
    }

    return { found, write, putBack, discard, saved, left, stop };
}
