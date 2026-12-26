<script setup lang="ts">
import { Head, Link, setLayoutProps, usePage } from '@inertiajs/vue3';
import { AlertTriangle, Copy, Save } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { provideWritingHelp } from '@/components/ai/writingHelpContext';
import EntryConflict from '@/components/entries/EntryConflict.vue';
import EntryForm from '@/components/entries/EntryForm.vue';
import EntryPageBody from '@/components/entries/EntryPageBody.vue';
import EntryProposals from '@/components/entries/EntryProposals.vue';
import EntryHistory from '@/components/entries/EntryHistory.vue';
import KeptTextNotice from '@/components/entries/KeptTextNotice.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { useEntryForm } from '@/composables/useEntryForm';
import type { EntryNames } from '@/lib/entryDiff';
import { keptKey } from '@/lib/keptText';
import { builder, index as models } from '@/routes/admin/models';
import {
    create,
    edit,
    index,
    preview,
    update,
} from '@/routes/admin/models/entries';
import type { BlockTypeJson, LinkLabel, ModelSchemaJson } from '@/types/schema';

const props = defineProps<{
    model: { id: number; label: string };
    schema: ModelSchemaJson;
    entry: {
        id: number;
        /** Goes back with the save, which is refused if it is out of date. */
        version: number;
        created_at: string;
        /** Who made it: a name, a former member, or unknown for an old entry. */
        author: { state: 'known' | 'former' | 'unknown'; name: string | null };
        /** When a save last changed it and who did, when that is known. */
        saved_at: string | null;
        saved_by: string | null;
        /** Whether this account may save changes to this entry. */
        can_update: boolean;
        refused: string | null;
        published: boolean;
        /** Null where the model has no drafts to tell apart. */
        state: 'draft' | 'published' | null;
    };
    values: Record<string, unknown>;
    publishLocked: string | null;
    /** Changes to this entry that wait for a person, oldest first. */
    proposals: InstanceType<typeof EntryProposals>['$props']['proposals'];
    /** The names of the files these values point at, by uuid. */
    files: Record<string, string>;
    /** How the entries this one links to read, by field key, then entry id. */
    links: Record<string, Record<string, LinkLabel>>;
    /** What a blocks field offers, empty for a model without one. */
    blockTypes: BlockTypeJson[];
    /** The host of the outside website that can show this entry, if any. */
    previewOn: string | null;
}>();

provideWritingHelp(props.model.id);

const { can } = useAbilities();

setLayoutProps({
    breadcrumbs: [
        // The list of models is closed to roles that only write entries.
        ...(can('models.view') ? [{ title: 'Models', href: models() }] : []),
        { title: props.model.label, href: index(props.model.id) },
        {
            title: 'Edit entry',
            href: edit({ model: props.model.id, entry: props.entry.id }),
        },
    ],
});

const canUpdate = computed(() => props.entry.can_update);

const {
    schema: openedSchema,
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
    discardKept,
    updateValue,
    keepMine,
    takeTheirs,
    submit,
} = useEntryForm(
    props.schema,
    props.values,
    props.entry.version,
    props.publishLocked,
    {
        keep: props.entry.can_update
            ? {
                  key: keptKey(
                      usePage().props.auth.user.id,
                      props.model.id,
                      props.entry.id,
                  ),
              }
            : undefined,
    },
);

const form = useTemplateRef('form');
// Drawn anew once the text is back, so fields that read their value only when
// they appear, such as the names of chosen files, read it again.
const restored = ref(0);

async function answerKept(back: boolean) {
    if (back) {
        putBack();
        restored.value++;
    } else {
        discardKept();
    }

    await nextTick();
    form.value?.focusFirst();
}

// The page's props are replaced when a refused save comes back, so what the
// person opened is kept here to compare with.
let opened = { values: props.values, files: props.files, links: props.links };

const names = computed<EntryNames>(() => ({
    blockTypes: props.blockTypes,
    files: { ...opened.files, ...props.files },
    links: Object.fromEntries(
        openedSchema.fields.map(({ key }) => [
            key,
            { ...opened.links[key], ...props.links[key] },
        ]),
    ),
}));

function save() {
    submit(
        update({ model: props.model.id, entry: props.entry.id }).url,
        'put',
        () => settle(takeTheirs),
    );
}

function settle(how: typeof keepMine) {
    how(props.values, props.entry.version);
    opened = { values: props.values, files: props.files, links: props.links };
}

function keepAndSave() {
    settle(keepMine);
    save();
}

const created = new Date(props.entry.created_at).toLocaleString();

/** "Created 5 Oct, 10:20 by Ada." */
const description = (() => {
    const { author } = props.entry;
    const by =
        author.state === 'known'
            ? ` by ${author.name}`
            : author.state === 'former'
              ? ' by a former member'
              : '';

    return `Created ${created}${by}.`;
})();

/** Beside the button, where the eye is after a save. */
const saveState = computed(() => {
    if (dirty.value) {
        return props.previewOn
            ? 'You have unsaved changes. A preview shows only what is saved.'
            : 'You have unsaved changes.';
    }

    const { saved_at: savedAt, saved_by: savedBy } = props.entry;
    const at = savedAt ? ` ${new Date(savedAt).toLocaleString()}` : '';
    const by = savedBy ? ` by ${savedBy}` : '';

    return at || by ? `Last saved${at}${by}.` : '';
});
</script>

<template>
    <Head :title="`Edit ${model.label}`" />

    <EntryPageBody>
        <PageHeader :title="`Edit ${model.label}`" :description="description">
            <template #actions>
                <Badge
                    v-if="entry.state"
                    :variant="
                        entry.state === 'published' ? 'secondary' : 'outline'
                    "
                >
                    {{ entry.state === 'published' ? 'Published' : 'Draft' }}
                </Badge>
                <Button
                    v-if="can('entries.create', model.id)"
                    variant="outline"
                    as-child
                >
                    <Link
                        :href="create(model.id, { query: { copy: entry.id } })"
                    >
                        <Copy />
                        Make a copy
                    </Link>
                </Button>
                <EntryHistory
                    :model-id="model.id"
                    :entry-id="entry.id"
                    :schema="schema"
                    :unsaved="dirty"
                />
            </template>
        </PageHeader>

        <KeptTextNotice
            v-if="keptText"
            :at="keptText.at"
            :saved-since="keptText.savedSince"
            :labels="keptText.labels"
            :more="keptText.more"
            :replaces-typed="keptText.replacesTyped"
            :replaced="keptText.replaced"
            :disabled="processing"
            @put-back="answerKept(true)"
            @discard="answerKept(false)"
        />

        <p
            v-if="!canUpdate"
            class="rounded-lg border px-4 py-3 text-sm text-muted-foreground"
        >
            <template v-if="entry.refused">{{ entry.refused }}</template>
            <template v-else>
                You can look at this entry but not change it. Your role lets you
                change only the entries you created.
            </template>
        </p>
        <p v-else-if="entry.published" class="text-sm text-muted-foreground">
            This entry is published, so what you save is public at once.
        </p>

        <EntryProposals
            :proposals="proposals"
            :schema="schema"
            :names="names"
            :model-id="model.id"
            :entry-id="entry.id"
            :published="entry.published"
            :may-dismiss="canUpdate || entry.refused !== null"
            :unsaved="dirty"
        />

        <EntryConflict
            v-if="conflict"
            :schema="openedSchema"
            :opened="opened.values"
            :latest="props.values"
            :names="names"
            :mine="changed"
            :saved-by="entry.saved_by"
            :processing="processing"
            @keep="keepAndSave"
            @load="settle(takeTheirs)"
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
            :links="names.links"
            :files="names.files"
            :disabled="processing || !canUpdate"
            :publish-locked="canUpdate ? publishLocked : null"
            :builder-href="
                can('models.update', model.id)
                    ? builder(model.id).url
                    : undefined
            "
            @update:values="updateValue"
        />

        <div class="flex flex-wrap items-center gap-2">
            <Button
                v-if="canUpdate"
                :disabled="processing || conflict"
                @click="save"
            >
                <Spinner v-if="processing" />
                <Save v-if="!processing" />
                Save
            </Button>
            <Button variant="secondary" as-child>
                <Link :href="index(model.id)">{{
                    dirty ? 'Cancel' : 'Back'
                }}</Link>
            </Button>
            <!-- A plain link: Inertia's Link would load or prefetch it here. -->
            <Button v-if="previewOn" variant="outline" as-child>
                <a
                    :href="preview({ model: model.id, entry: entry.id }).url"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    Preview on {{ previewOn }}
                </a>
            </Button>
            <p role="status" class="ml-1 text-sm text-muted-foreground">
                {{ saveState }}
            </p>
        </div>
    </EntryPageBody>
</template>
