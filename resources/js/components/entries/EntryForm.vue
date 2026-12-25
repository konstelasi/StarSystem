<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { provideEntryForm } from '@/components/entries/entryFormContext';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { rendererFor } from '@/fields';
import { readBlocks } from '@/lib/blocks';
import { errorsPerSlot, firstError } from '@/lib/entryErrors';
import { blockName, slotName } from '@/lib/modelSchema';
import type { FieldSpecJson, LinkLabel, ModelSchemaJson } from '@/types/schema';

/**
 * The real form editors fill in for an entry: the same field renderers the
 * builder's preview uses, keyed by the field's key (not its uuid) since
 * that's the name StarDust stores the value under.
 */
const props = withDefaults(
    defineProps<{
        schema: ModelSchemaJson;
        values: Record<string, unknown>;
        errors: Record<string, string>;
        /** What the server said about parts of a field, by field key. */
        errorsInside?: Record<string, Record<string, string>>;
        disabled?: boolean;
        /** The published box, when this person may not publish. It is shown switched off. */
        publishLocked?: string | null;
        /** Where to add fields, for the message a fieldless model shows. */
        builderHref?: string;
        /** How the entries this one links to read, by field key, then entry id. */
        links?: Record<string, Record<string, LinkLabel>>;
        /** The names of the files this entry points at, by uuid. */
        files?: Record<string, string>;
    }>(),
    {
        links: () => ({}),
        files: () => ({}),
        errorsInside: () => ({}),
        publishLocked: null,
    },
);

// Tells fields they sit in a real form, what to call the entries and files
// they point at, and a blocks field which block was refused.
const wanted = provideEntryForm({
    links: computed(() => props.links),
    files: computed(() => props.files),
    errorsInside: computed(() => props.errorsInside),
    firstError: computed(
        () => firstError(props.schema, props.errors)?.field.key ?? null,
    ),
});

const emit = defineEmits<{ 'update:values': [key: string, value: unknown] }>();

const fieldsIn = (slotId: string | null) =>
    props.schema.fields.filter((field) => field.layout_slot === slotId);

const topLevel = computed(() => fieldsIn(null));
const lockedLabel = computed(
    () =>
        props.schema.fields.find((field) => field.key === props.publishLocked)
            ?.label,
);
const isEmpty = computed(() => props.schema.fields.length === 0);

function update(field: FieldSpecJson, value: unknown) {
    emit('update:values', field.key, value);
}

/** The open tab of each tabs block, by block id. */
const openTabs = ref<Record<string, string>>(
    Object.fromEntries(
        props.schema.layout
            .filter((block) => block.kind === 'tabs' && block.slots.length > 0)
            .map((block) => [block.id, block.slots[0].id]),
    ),
);

const errorCounts = computed(() => errorsPerSlot(props.schema, props.errors));

// A click on a block in the page shown beside the form. One field answers,
// the first that holds the id, and its tab is opened if it is on one.
useEventListener(window, 'starsystem:open-block', (event: Event) => {
    const { id } = (event as CustomEvent<{ id: string }>).detail;
    const field = props.schema.fields.find(
        (field) =>
            field.type === 'blocks' &&
            readBlocks(props.values[field.key]).some(
                (block) => block.id === id,
            ),
    );

    if (field === undefined) {
        return;
    }

    const tabs = props.schema.layout.find(
        (block) =>
            block.kind === 'tabs' &&
            block.slots.some((slot) => slot.id === field.layout_slot),
    );

    if (tabs !== undefined) {
        openTabs.value[tabs.id] = field.layout_slot as string;
    }

    wanted.value = { field: field.key, block: id };
});

const root = useTemplateRef<HTMLElement>('root');

defineExpose({
    /** Puts the cursor in the first thing that takes it. */
    focusFirst() {
        root.value
            ?.querySelector<HTMLElement>(
                'input:not([type="hidden"]):not(:disabled), textarea:not(:disabled), select:not(:disabled), button:not(:disabled), [contenteditable="true"]',
            )
            ?.focus();
    },
});

/**
 * After a failed save, open the tab holding the first error and focus that
 * field, so an error on a hidden tab never looks like a save that did
 * nothing.
 */
watch(
    () => props.errors,
    async (errors) => {
        const place = firstError(props.schema, errors);

        if (place === null) {
            return;
        }

        if (place.blockId !== null && place.blockId in openTabs.value) {
            openTabs.value[place.blockId] = place.slotId as string;
        }

        // A field with problems inside opens the part and focuses the input
        // itself.
        if (Object.keys(props.errorsInside[place.field.key] ?? {}).length > 0) {
            await nextTick();
            document
                .getElementById(`field-${place.field.uuid}-label`)
                ?.scrollIntoView({ block: 'center' });

            return;
        }

        // A tab's content mounts when it opens, so its field may need a
        // frame after the tick before it exists.
        await nextTick();
        const id = `field-${place.field.uuid}`;
        const input =
            document.getElementById(id) ??
            (await new Promise<HTMLElement | null>((resolve) =>
                requestAnimationFrame(() =>
                    resolve(document.getElementById(id)),
                ),
            ));

        input?.scrollIntoView({ block: 'center' });
        input?.focus({ preventScroll: true });
    },
);
</script>

<template>
    <p
        v-if="isEmpty"
        class="rounded-lg border border-dashed px-4 py-10 text-center text-sm text-muted-foreground"
    >
        This model has no fields yet.
        <Link
            v-if="builderHref"
            :href="builderHref"
            class="font-medium text-foreground underline underline-offset-4"
        >
            Add some in the model builder first.
        </Link>
        <template v-else>Add some in the model builder first.</template>
    </p>

    <div v-else ref="root" class="@container grid max-w-2xl gap-6">
        <p v-if="lockedLabel" class="text-sm text-muted-foreground">
            You can save entries of this model but not publish them, so "{{
                lockedLabel
            }}" stays as it is.
        </p>
        <template v-for="field in topLevel" :key="field.uuid">
            <component
                :is="rendererFor(field.type)"
                :field="field"
                :model-value="values[field.key]"
                :error="errors[field.key]"
                :disabled="disabled || field.key === publishLocked"
                @update:model-value="update(field, $event)"
            />
        </template>

        <template v-for="block in schema.layout" :key="block.id">
            <fieldset
                v-if="block.kind === 'section'"
                class="grid gap-6 rounded-xl border p-4"
            >
                <legend class="px-1 text-sm font-semibold">
                    {{ blockName(block) }}
                </legend>
                <template
                    v-for="field in block.slots.flatMap((slot) =>
                        fieldsIn(slot.id),
                    )"
                    :key="field.uuid"
                >
                    <component
                        :is="rendererFor(field.type)"
                        :field="field"
                        :model-value="values[field.key]"
                        :error="errors[field.key]"
                        :disabled="disabled || field.key === publishLocked"
                        @update:model-value="update(field, $event)"
                    />
                </template>
            </fieldset>

            <Tabs
                v-else-if="block.kind === 'tabs'"
                v-model="openTabs[block.id]"
                class="gap-4"
            >
                <TabsList class="max-w-full justify-start overflow-x-auto">
                    <TabsTrigger
                        v-for="(slot, index) in block.slots"
                        :key="slot.id"
                        :value="slot.id"
                        class="flex-none"
                    >
                        {{ slotName(block, index) }}
                        <span
                            v-if="errorCounts[slot.id]"
                            class="ml-1 inline-flex items-center gap-1 text-xs font-medium text-destructive"
                        >
                            <span
                                class="size-1.5 rounded-full bg-destructive"
                                aria-hidden="true"
                            />
                            {{ errorCounts[slot.id] }}
                            <span class="sr-only">
                                {{
                                    errorCounts[slot.id] === 1
                                        ? 'error'
                                        : 'errors'
                                }}
                            </span>
                        </span>
                    </TabsTrigger>
                </TabsList>
                <TabsContent
                    v-for="slot in block.slots"
                    :key="slot.id"
                    :value="slot.id"
                    class="grid gap-6"
                >
                    <p
                        v-if="fieldsIn(slot.id).length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        No fields in this tab.
                    </p>
                    <template
                        v-for="field in fieldsIn(slot.id)"
                        :key="field.uuid"
                    >
                        <component
                            :is="rendererFor(field.type)"
                            :field="field"
                            :model-value="values[field.key]"
                            :error="errors[field.key]"
                            :disabled="disabled || field.key === publishLocked"
                            @update:model-value="update(field, $event)"
                        />
                    </template>
                </TabsContent>
            </Tabs>

            <div
                v-else
                class="grid gap-6 @xl:grid-cols-[repeat(auto-fit,minmax(14rem,1fr))]"
            >
                <div
                    v-for="slot in block.slots"
                    :key="slot.id"
                    class="grid content-start gap-6"
                >
                    <template
                        v-for="field in fieldsIn(slot.id)"
                        :key="field.uuid"
                    >
                        <component
                            :is="rendererFor(field.type)"
                            :field="field"
                            :model-value="values[field.key]"
                            :error="errors[field.key]"
                            :disabled="disabled || field.key === publishLocked"
                            @update:model-value="update(field, $event)"
                        />
                    </template>
                </div>
            </div>
        </template>
    </div>
</template>
