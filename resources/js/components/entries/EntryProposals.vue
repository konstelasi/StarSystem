<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FieldChangeView from '@/components/entries/FieldChangeView.vue';
import { Button } from '@/components/ui/button';
import { entryChanges } from '@/lib/entryDiff';
import type { EntryNames, EntryValues } from '@/lib/entryDiff';
import { relativeTime } from '@/lib/time';
import { accept, destroy } from '@/routes/admin/models/entries/proposals';
import type { ModelSchemaJson } from '@/types/schema';

/**
 * Stands above the form while changes to this entry wait for a person, with
 * what each would change and the buttons that decide on it.
 */
const props = defineProps<{
    proposals: {
        id: number;
        /** The name of the connection that suggests it. */
        key: string;
        reason: string | null;
        created_at: string;
        /** Only the fields it would change, by field key. */
        before: EntryValues;
        after: EntryValues;
        /** The labels of the fields that changed since. */
        stale: string[];
        /** Why this person can't accept it. */
        blocked: string | null;
    }[];
    schema: ModelSchemaJson;
    names: EntryNames;
    modelId: number;
    entryId: number;
    published: boolean;
    /** Whether this person's role lets them change the entry. */
    mayDismiss: boolean;
    /** Whether the form holds changes that aren't saved. */
    unsaved: boolean;
}>();

const shown = computed(() =>
    props.proposals.map((proposal) => ({
        ...proposal,
        changes: entryChanges(
            props.schema.fields,
            proposal.before,
            proposal.after,
            props.names,
        ),
        canAccept: proposal.stale.length === 0 && proposal.blocked === null,
    })),
);

const busy = ref(false);

const address = (proposal: number) => ({
    model: props.modelId,
    entry: props.entryId,
    proposal,
});

function acceptIt(proposal: number) {
    busy.value = true;

    router.post(
        accept(address(proposal)).url,
        {},
        {
            // The form starts over from the saved values.
            preserveState: false,
            onFinish: () => (busy.value = false),
        },
    );
}

function dismissIt(proposal: number) {
    busy.value = true;

    router.delete(destroy(address(proposal)).url, {
        preserveScroll: true,
        onFinish: () => (busy.value = false),
    });
}
</script>

<template>
    <section
        v-for="proposal in shown"
        :key="proposal.id"
        class="grid max-w-2xl gap-4 rounded-lg border p-4"
        data-test="entry-proposal"
    >
        <div class="space-y-1">
            <h2 class="text-base">
                {{ proposal.key }} suggests a change
                <span class="text-sm font-normal text-muted-foreground">
                    · {{ relativeTime(proposal.created_at) }}
                </span>
            </h2>
            <p v-if="proposal.reason" class="text-sm break-words">
                “{{ proposal.reason }}”
            </p>
        </div>

        <FieldChangeView
            v-for="change in proposal.changes"
            :key="change.field.uuid"
            :change="change"
        />

        <p v-if="proposal.stale.length > 0" class="text-sm text-destructive">
            {{ proposal.stale.join(', ') }}
            {{ proposal.stale.length === 1 ? 'was' : 'were' }} changed after
            this was suggested, so it no longer fits. Dismiss it, or make the
            change by hand.
        </p>
        <p v-else-if="proposal.blocked" class="text-sm text-muted-foreground">
            {{ proposal.blocked }}
        </p>
        <p v-else-if="published" class="text-sm text-muted-foreground">
            Accepting it changes the page visitors see at once.
        </p>

        <div
            v-if="proposal.canAccept || mayDismiss"
            class="flex flex-wrap items-center gap-2"
        >
            <Button
                v-if="proposal.canAccept"
                :disabled="busy || unsaved"
                @click="acceptIt(proposal.id)"
            >
                Accept and save
            </Button>
            <Button
                v-if="mayDismiss"
                variant="outline"
                :disabled="busy"
                @click="dismissIt(proposal.id)"
            >
                Dismiss
            </Button>
            <p
                v-if="proposal.canAccept && unsaved"
                class="text-sm text-muted-foreground"
            >
                Save or undo your own changes first.
            </p>
        </div>
    </section>
</template>
