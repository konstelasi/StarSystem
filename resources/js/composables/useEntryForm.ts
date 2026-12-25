import type { FormDataConvertible } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { asString, numberSetting, stringSetting } from '@/fields/support';
import { formValue, initialValue } from '@/fields/values';
import { ADDRESS_MAX_LENGTH, addressFrom } from '@/lib/address';
import { readBlocks } from '@/lib/blocks';
import { insideById, sortErrors } from '@/lib/entryErrors';
import type { ModelSchemaJson } from '@/types/schema';

type Values = Record<string, unknown>;

/**
 * The state behind the new and edit entry pages: the values keyed by
 * field key, the server's errors per field and for the form, and the submit.
 * Leaving with unsaved changes asks first.
 *
 * `stored` is an existing entry's values as the server keeps them; without
 * it every field starts as a new entry's would, except that a published box
 * this person may not tick (`publishLocked`) starts unticked whatever its
 * default. `version` is the version they belong to. The server refuses a save
 * made from an older one, and `conflict` then stays true until keepMine() or
 * takeTheirs() settles it.
 */
export function useEntryForm(
    schema: ModelSchemaJson,
    stored?: Values,
    version?: number,
    publishLocked: string | null = null,
) {
    const toForm = (from?: Values): Values =>
        Object.fromEntries(
            schema.fields.map((field) => [
                field.key,
                from
                    ? formValue(field, from[field.key])
                    : field.key === publishLocked
                      ? false
                      : initialValue(field),
            ]),
        );

    // What the form started from, to know what this person changed.
    const start = ref<Values>(toForm(stored));
    const basedOn = ref(version);

    const values = ref<Values>(toForm(stored));
    const errors = ref<Record<string, string>>({});
    const errorsInside = ref<Record<string, Record<string, string>>>({});
    const formError = ref<string | null>(null);
    const processing = ref(false);
    const conflict = ref(false);

    /** The keys of the fields this person changed. */
    const changed = computed(() =>
        Object.keys(values.value).filter(
            (key) =>
                JSON.stringify(values.value[key]) !==
                JSON.stringify(start.value[key]),
        ),
    );
    const dirty = computed(() => changed.value.length > 0);
    useLeaveGuard(dirty);

    /** The keys whose value this form filled in and nobody has changed. */
    const filledIn = new Set<string>();

    function updateValue(key: string, value: unknown) {
        values.value[key] = value;
        filledIn.delete(key);
        fillInFrom(key);
    }

    /**
     * Passes a text on to the fields that fill themselves in from it, unless
     * they hold something else, so an address people already use never moves.
     */
    function fillInFrom(key: string) {
        const source = schema.fields.find((field) => field.key === key);

        for (const field of schema.fields) {
            const held = asString(values.value[field.key]);

            if (
                field.type !== 'text' ||
                stringSetting(field, 'fill_from')?.toLowerCase() !==
                    source?.uuid ||
                (held !== '' && !filledIn.has(field.key))
            ) {
                continue;
            }

            const address = addressFrom(
                asString(values.value[key]),
                Math.min(
                    numberSetting(field, 'max_length') ?? ADDRESS_MAX_LENGTH,
                    ADDRESS_MAX_LENGTH,
                ),
            );

            if (address !== held) {
                values.value[field.key] = address;
                filledIn.add(field.key);
                fillInFrom(field.key);
            }
        }
    }

    /** From here on the form counts from the entry as it is now. */
    function settle(mine: Values, latest: Values, latestVersion: number) {
        start.value = toForm(latest);
        values.value = { ...toForm(latest), ...mine };
        basedOn.value = latestVersion;
        filledIn.clear();
        errors.value = {};
        errorsInside.value = {};
        conflict.value = false;
    }

    /** Keeps the fields this person changed and takes every other newer value. */
    function keepMine(latest: Values, latestVersion: number) {
        const mine = changed.value.map((key) => [key, values.value[key]]);

        settle(Object.fromEntries(mine), latest, latestVersion);
    }

    function takeTheirs(latest: Values, latestVersion: number) {
        settle({}, latest, latestVersion);
    }

    /**
     * `onSaved` is for a page that stays open after a save. It runs once the
     * page holds the entry as it was saved. `extra` is sent beside the
     * fields.
     */
    function submit(
        url: string,
        method: 'post' | 'put',
        onSaved?: () => void,
        extra: Record<string, FormDataConvertible> = {},
    ) {
        processing.value = true;
        errors.value = {};
        errorsInside.value = {};
        formError.value = null;

        router.visit(url, {
            method,
            data: {
                fields: values.value as Record<string, FormDataConvertible>,
                ...(basedOn.value === undefined
                    ? {}
                    : { version: basedOn.value }),
                ...extra,
            },
            preserveScroll: true,
            // A refused save must not rebuild the page from the stored
            // values, which would drop what was typed. One that stays open
            // keeps its open tab too.
            preserveState: onSaved === undefined ? 'errors' : true,
            // The new props reach the page on the next tick.
            onSuccess: () => {
                if (onSaved !== undefined) {
                    void nextTick(onSaved);
                }
            },
            onError: ({ version: outdated, ...serverErrors }) => {
                // A browser won't put the cursor in an input that is off, so
                // they come on before the page moves to the first mistake.
                processing.value = false;

                const sorted = sortErrors(schema, serverErrors);

                // Blocks are named by place, which is only right for the list
                // as it was sent.
                for (const { key, type } of schema.fields) {
                    if (type === 'blocks' && sorted.inside[key]) {
                        sorted.inside[key] = insideById(
                            sorted.inside[key],
                            readBlocks(values.value[key]),
                        );
                    }
                }

                errors.value = sorted.fields;
                errorsInside.value = sorted.inside;
                formError.value = sorted.form;
                conflict.value = outdated !== undefined;
            },
            onFinish: () => {
                processing.value = false;
            },
        });
    }

    // The schema the form was opened with: after a refusal the page's props
    // are sent again, and a renamed field would drop out with its text.
    return {
        schema,
        values,
        errors,
        errorsInside,
        formError,
        processing,
        conflict,
        changed,
        dirty,
        updateValue,
        keepMine,
        takeTheirs,
        submit,
    };
}
