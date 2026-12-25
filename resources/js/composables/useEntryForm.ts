import type { FormDataConvertible } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { formValue, initialValue } from '@/fields/values';
import { sortErrors } from '@/lib/entryErrors';
import type { ModelSchemaJson } from '@/types/schema';

/**
 * The state behind the new and edit entry pages: the values keyed by
 * field key, the server's errors per field and for the form, and the submit. Leaving with
 * unsaved changes asks first.
 *
 * `stored` is an existing entry's values as the server keeps them; without
 * it every field starts as a new entry's would, except that a published box
 * this person may not tick (`publishLocked`) starts unticked whatever its
 * default.
 */
export function useEntryForm(
    schema: ModelSchemaJson,
    stored?: Record<string, unknown>,
    publishLocked: string | null = null,
) {
    const values = ref<Record<string, unknown>>(
        Object.fromEntries(
            schema.fields.map((field) => [
                field.key,
                stored
                    ? formValue(field, stored[field.key])
                    : field.key === publishLocked
                      ? false
                      : initialValue(field),
            ]),
        ),
    );
    const errors = ref<Record<string, string>>({});
    const formError = ref<string | null>(null);
    const processing = ref(false);

    const initial = JSON.stringify(values.value);
    useLeaveGuard(computed(() => JSON.stringify(values.value) !== initial));

    function updateValue(key: string, value: unknown) {
        values.value[key] = value;
    }

    function submit(url: string, method: 'post' | 'put') {
        processing.value = true;
        errors.value = {};
        formError.value = null;

        router.visit(url, {
            method,
            data: {
                fields: values.value as Record<string, FormDataConvertible>,
            },
            preserveScroll: true,
            // A refused save must not rebuild the page from the stored
            // values, which would drop what was typed.
            preserveState: 'errors',
            onError: (serverErrors) => {
                const sorted = sortErrors(schema, serverErrors);

                errors.value = sorted.fields;
                formError.value = sorted.form;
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
        formError,
        processing,
        updateValue,
        submit,
    };
}
