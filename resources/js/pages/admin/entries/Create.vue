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
import { builder, index as models } from '@/routes/admin/models';
import { create, index, store } from '@/routes/admin/models/entries';
import type { ModelSchemaJson } from '@/types/schema';

const props = defineProps<{
    model: { id: number; label: string };
    schema: ModelSchemaJson;
    publishLocked: string | null;
    refused: string | null;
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
</script>

<template>
    <Head :title="`New ${model.label}`" />

    <EntryPageBody>
        <PageHeader :title="`New ${model.label}`" />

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
            :builder-href="
                can('models.update', model.id)
                    ? builder(model.id).url
                    : undefined
            "
            @update:values="updateValue"
        />

        <div class="flex gap-2">
            <Button
                :disabled="processing || refused !== null"
                @click="submit(store(model.id).url, 'post')"
            >
                <Spinner v-if="processing" />
                <Save v-if="!processing" />
                Create
            </Button>
            <Button variant="secondary" as-child>
                <Link :href="index(model.id)">Cancel</Link>
            </Button>
        </div>
    </EntryPageBody>
</template>
