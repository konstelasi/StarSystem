<script setup lang="ts">
import { computed, onMounted, useTemplateRef } from 'vue';
import FieldChangeView from '@/components/entries/FieldChangeView.vue';
import { Button } from '@/components/ui/button';
import { entryChanges } from '@/lib/entryDiff';
import type { EntryNames, EntryValues } from '@/lib/entryDiff';
import type { ModelSchemaJson } from '@/types/schema';

/**
 * Stands above the form after a save was refused because somebody else saved
 * first. It shows what they changed and asks whose values go on. The form
 * below it still holds everything this person typed.
 */
const props = defineProps<{
    schema: ModelSchemaJson;
    /** The entry as this person opened it, and as it is now. */
    opened: EntryValues;
    latest: EntryValues;
    names: EntryNames;
    /** Keys of the fields this person changed. */
    mine: string[];
    savedBy: string | null;
    processing: boolean;
}>();

const emit = defineEmits<{ keep: []; load: [] }>();

const changes = computed(() =>
    entryChanges(props.schema.fields, props.opened, props.latest, props.names),
);

const both = (key: string) => props.mine.includes(key);

const box = useTemplateRef<HTMLElement>('box');

onMounted(() => {
    box.value?.scrollIntoView({ block: 'start' });
    box.value?.focus({ preventScroll: true });
});
</script>

<template>
    <section
        ref="box"
        role="alert"
        tabindex="-1"
        class="grid max-w-2xl scroll-mt-4 gap-5 rounded-lg border border-destructive/50 p-4 outline-none"
        data-test="entry-conflict"
    >
        <div class="space-y-1">
            <h2 class="text-base">
                {{ savedBy ?? 'Somebody' }} saved this entry while you were
                editing it
            </h2>
            <p class="text-sm text-muted-foreground">
                Your changes are not saved yet, and everything you typed is
                still in the form below.
                {{
                    changes.length > 0
                        ? 'This is what changed in the meantime.'
                        : 'Nothing you can see here changed in the meantime.'
                }}
            </p>
        </div>

        <FieldChangeView
            v-for="change in changes"
            :key="change.field.uuid"
            :change="change"
        >
            <span
                v-if="both(change.field.key)"
                class="text-xs font-normal text-destructive"
            >
                You changed this too
            </span>
        </FieldChangeView>

        <div class="grid gap-2">
            <div class="flex flex-wrap gap-2">
                <Button :disabled="processing" @click="emit('keep')">
                    Keep mine
                </Button>
                <Button
                    variant="outline"
                    :disabled="processing"
                    @click="emit('load')"
                >
                    Load theirs
                </Button>
            </div>
            <p class="text-sm text-muted-foreground">
                Keep mine saves the fields you changed and takes the newer value
                of every other field. Load theirs drops what you typed.
            </p>
        </div>
    </section>
</template>
