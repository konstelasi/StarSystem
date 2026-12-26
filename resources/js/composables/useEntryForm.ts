import type { FormDataConvertible } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import { useKeptText } from '@/composables/useKeptText';
import type { Keeping } from '@/composables/useKeptText';
import { LEAVE_MESSAGE, useLeaveGuard } from '@/composables/useLeaveGuard';
import { asString, numberSetting, stringSetting } from '@/fields/support';
import { formValue, initialValue } from '@/fields/values';
import { ADDRESS_MAX_LENGTH, addressFrom } from '@/lib/address';
import { readBlocks } from '@/lib/blocks';
import { insideById, sortErrors } from '@/lib/entryErrors';
import type { FieldSpecJson, ModelSchemaJson } from '@/types/schema';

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
 *
 * `filled` goes over a blank form, such as the values of a copy, and counts as
 * unsaved. With `keep`, what is typed is also kept in this browser, and
 * `keptText` says when an earlier visit left some for putBack().
 */
export function useEntryForm(
    schema: ModelSchemaJson,
    stored?: Values,
    version?: number,
    publishLocked: string | null = null,
    { filled, keep }: { filled?: Values; keep?: Keeping } = {},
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

    const values = ref<Values>({ ...toForm(stored), ...filled });
    // What it holds before anyone types.
    const untouched = ref<Values>({ ...toForm(stored), ...filled });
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

    const keeper = useKeptText(keep, {
        fields: schema.fields,
        values,
        untouched,
        version: basedOn,
        locked: publishLocked,
    });
    useLeaveGuard(dirty, LEAVE_MESSAGE, keeper.left);

    /** What earlier visits typed and never saved, one at a time until answered. */
    const keptText = computed(() => {
        const text = keeper.found.value;

        return text === null
            ? null
            : {
                  at: text.at,
                  savedSince:
                      text.version !== null && text.version !== basedOn.value,
                  labels: schema.fields
                      .filter((field) => field.key in text.fields)
                      .map((field) => field.label),
                  more: keeper.more.value,
                  replacesTyped: keeper.replacesTyped.value,
                  replaced: text.replaced === true,
              };
    });

    /** The keys whose value this form filled in and nobody has changed. */
    const filledIn = new Set<string>();

    function updateValue(key: string, value: unknown) {
        values.value[key] = value;
        filledIn.delete(key);
        fillInFrom(key);
    }

    function addressOf(field: FieldSpecJson, text: string): string {
        return addressFrom(
            text,
            Math.min(
                numberSetting(field, 'max_length') ?? ADDRESS_MAX_LENGTH,
                ADDRESS_MAX_LENGTH,
            ),
        );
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

            const address = addressOf(field, asString(values.value[key]));

            if (address !== held) {
                values.value[field.key] = address;
                filledIn.add(field.key);
                fillInFrom(field.key);
            }
        }
    }

    /** The blocks of one field, with those hidden in `latest` hidden. */
    function keepHidden(key: string, latest: unknown) {
        const hidden = new Set(
            readBlocks(latest)
                .filter((block) => block.hidden)
                .map((block) => block.id),
        );

        values.value[key] = readBlocks(values.value[key]).map((block) =>
            hidden.has(block.id) ? { ...block, hidden: true } : block,
        );
    }

    /**
     * Fills in what an earlier visit left. An address that still follows its
     * title goes on following it.
     */
    function putBack() {
        // Read first, since nothing is left to compare with afterwards.
        const savedSince = keptText.value?.savedSince === true;
        const { keys, extra } = keeper.putBack();

        for (const field of schema.fields) {
            const from = stringSetting(field, 'fill_from')?.toLowerCase();
            const source = schema.fields.find((other) => other.uuid === from);

            if (!keys.includes(field.key)) {
                continue;
            }

            filledIn.delete(field.key);

            // Somebody may have hidden a block since, and old text must not
            // put it online again.
            if (savedSince && field.type === 'blocks') {
                keepHidden(field.key, untouched.value[field.key]);
            }

            if (
                source !== undefined &&
                asString(untouched.value[field.key]) === '' &&
                asString(values.value[field.key]) ===
                    addressOf(field, asString(values.value[source.key]))
            ) {
                filledIn.add(field.key);
            }
        }

        // What the store holds follows the blocks hidden above.
        keeper.write();

        return { keys, extra };
    }

    /** From here on the form counts from the entry as it is now. */
    function settle(mine: Values, latest: Values, latestVersion: number) {
        start.value = toForm(latest);
        untouched.value = toForm(latest);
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
        // A save can end on the login page, and the text has to outlast that.
        keeper.write();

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
            onSuccess: (page) => {
                // A session that has ended sends a save to the login page,
                // which Inertia counts as a success.
                if (page.component.startsWith('admin/entries/')) {
                    keeper.saved();
                } else {
                    keeper.stop();
                }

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
        keptText,
        putBack,
        discardKept: keeper.discard,
        updateValue,
        keepMine,
        takeTheirs,
        submit,
    };
}
