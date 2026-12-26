<script setup lang="ts">
import { Head, Link, setLayoutProps, usePage } from '@inertiajs/vue3';
import { AlertTriangle, Save } from '@lucide/vue';
import { nextTick, ref, useTemplateRef } from 'vue';
import { provideWritingHelp } from '@/components/ai/writingHelpContext';
import EntryForm from '@/components/entries/EntryForm.vue';
import EntryPageBody from '@/components/entries/EntryPageBody.vue';
import KeptTextNotice from '@/components/entries/KeptTextNotice.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { useEntryForm } from '@/composables/useEntryForm';
import { copyValues } from '@/lib/entryCopy';
import { keptKey } from '@/lib/keptText';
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

// Kept from the opening, since a refused save comes back without it when the
// original has been deleted for good meanwhile.
const original = props.copy;

// A copy is filled in over a blank form, so all of it counts as unsaved.
const copied = original
    ? copyValues(props.schema.fields, original.values)
    : null;

const {
    schema: openedSchema,
    values,
    errors,
    errorsInside,
    formError,
    processing,
    keptText,
    putBack,
    discardKept,
    updateValue,
    submit,
} = useEntryForm(props.schema, undefined, undefined, props.publishLocked, {
    filled: copied?.values,
    keep:
        props.refused === null
            ? {
                  key: keptKey(
                      usePage().props.auth.user.id,
                      props.model.id,
                      original ? `copy-${original.of}` : 'new',
                  ),
                  // A copy's blocks have new ids on every visit, so kept
                  // blocks need the list of which came from which.
                  extra: () => (copied ? { blockIds: copied.blockIds } : {}),
              }
            : undefined,
});

const form = useTemplateRef('form');
// Drawn anew once the text is back, so fields that read their value only when
// they appear, such as the names of chosen files, read it again.
const restored = ref(0);

async function answerKept(back: boolean) {
    if (back) {
        const { keys, extra } = putBack();
        const blockIds = extra.blockIds as
            | Record<string, Record<string, string>>
            | undefined;

        for (const key of keys) {
            if (copied && blockIds?.[key]) {
                copied.blockIds[key] = blockIds[key];
            }
        }

        restored.value++;
    } else {
        discardKept();
    }

    await nextTick();
    form.value?.focusFirst();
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

        <KeptTextNotice
            v-if="keptText"
            :at="keptText.at"
            :saved-since="false"
            :labels="keptText.labels"
            :more="keptText.more"
            :replaces-typed="keptText.replacesTyped"
            :replaced="keptText.replaced"
            :disabled="processing"
            @put-back="answerKept(true)"
            @discard="answerKept(false)"
        />

        <Alert v-if="formError" variant="destructive" role="alert">
            <AlertTriangle />
            <AlertTitle>This entry wasn't saved</AlertTitle>
            <AlertDescription>{{ formError }}</AlertDescription>
        </Alert>

        <EntryForm
            ref="form"
            :key="restored"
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
