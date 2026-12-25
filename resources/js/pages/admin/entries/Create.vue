<script setup lang="ts">
import { Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { AlertTriangle, Save } from '@lucide/vue';
import { provideWritingHelp } from '@/components/ai/writingHelpContext';
import EntryForm from '@/components/entries/EntryForm.vue';
import EntryPageBody from '@/components/entries/EntryPageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { useEntryForm } from '@/composables/useEntryForm';
import { copyValues } from '@/lib/entryCopy';
import { builder, index as models } from '@/routes/admin/models';
import { create, index, store } from '@/routes/admin/models/entries';
import type { LinkLabel, ModelSchemaJson } from '@/types/schema';

const props = defineProps<{
    model: { id: number; label: string };
    schema: ModelSchemaJson;
    publishLocked: string | null;
    refused: string | null;
    /** The entry this one is a copy of, when it is one. */
    copy: {
        of: number;
        name: string;
        values: Record<string, unknown>;
        /** Whether saving puts it online, as the model has no drafts. */
        publicAtOnce: boolean;
        files: Record<string, string>;
        links: Record<string, Record<string, LinkLabel>>;
    } | null;
}>();

provideWritingHelp(props.model.id);

const { can } = useAbilities();

setLayoutProps({
    breadcrumbs: [
        // The list of models is closed to roles that only write entries.
        ...(can('models.view') ? [{ title: 'Models', href: models() }] : []),
        { title: props.model.label, href: index(props.model.id) },
        { title: 'New entry', href: create(props.model.id) },
    ],
});

const {
    schema: openedSchema,
    values,
    errors,
    errorsInside,
    formError,
    processing,
    updateValue,
    submit,
} = useEntryForm(props.schema, undefined, undefined, props.publishLocked);

// Kept from the opening, since a refused save comes back without it when the
// original has been deleted for good meanwhile.
const original = props.copy;

// A copy is filled in over a blank form, so all of it counts as unsaved.
const copied = original
    ? copyValues(openedSchema.fields, original.values)
    : null;

if (copied) {
    Object.assign(values.value, copied.values);
}

function save() {
    submit(
        store(props.model.id).url,
        'post',
        undefined,
        copied && original
            ? { copy_of: original.of, block_ids: copied.blockIds }
            : {},
    );
}
</script>

<template>
    <Head :title="`New ${model.label}`" />

    <EntryPageBody>
        <PageHeader :title="`New ${model.label}`" />

        <p v-if="original" class="text-sm text-muted-foreground">
            This is a copy of {{ original.name }}. It is saved when you press
            Save.
            <template v-if="original.publicAtOnce">
                Everything in {{ model.label }} is public, so the copy is public
                as soon as you save it.
            </template>
        </p>

        <p
            v-if="refused"
            class="rounded-lg border px-4 py-3 text-sm text-muted-foreground"
        >
            {{ refused }}
        </p>

        <Alert v-if="formError" variant="destructive" role="alert">
            <AlertTriangle />
            <AlertTitle>This entry wasn't saved</AlertTitle>
            <AlertDescription>{{ formError }}</AlertDescription>
        </Alert>

        <EntryForm
            :schema="openedSchema"
            :values="values"
            :errors="errors"
            :errors-inside="errorsInside"
            :disabled="processing || refused !== null"
            :publish-locked="publishLocked"
            :links="original?.links"
            :files="original?.files"
            :builder-href="
                can('models.update', model.id)
                    ? builder(model.id).url
                    : undefined
            "
            @update:values="updateValue"
        />

        <div class="flex gap-2">
            <Button :disabled="processing || refused !== null" @click="save">
                <Spinner v-if="processing" />
                <Save v-if="!processing" />
                {{ original ? 'Save' : 'Create' }}
            </Button>
            <Button variant="secondary" as-child>
                <Link :href="index(model.id)">Cancel</Link>
            </Button>
        </div>
    </EntryPageBody>
</template>
