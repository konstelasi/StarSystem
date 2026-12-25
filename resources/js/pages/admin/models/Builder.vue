<script setup lang="ts">
import { Head, router, setLayoutProps, usePoll } from '@inertiajs/vue3';
import { AlertTriangle, Braces, Eye, Hammer, Save } from '@lucide/vue';
import { computed, nextTick, ref, watch, watchEffect } from 'vue';
import SuggestFields from '@/components/ai/SuggestFields.vue';
import BlockInspector from '@/components/builder/BlockInspector.vue';
import BuilderCanvas from '@/components/builder/BuilderCanvas.vue';
import BuilderPalette from '@/components/builder/BuilderPalette.vue';
import { provideBuilder } from '@/components/builder/context';
import FieldInspector from '@/components/builder/FieldInspector.vue';
import FormPreview from '@/components/builder/FormPreview.vue';
import JsonEditor from '@/components/builder/JsonEditor.vue';
import ModelInspector from '@/components/builder/ModelInspector.vue';
import SaveDialog from '@/components/builder/SaveDialog.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useModelBuilder } from '@/composables/useModelBuilder';
import type { FieldStates } from '@/lib/modelSchema';
import { builder as builderPage, index } from '@/routes/admin/models';
import {
    abandon as abandonRoute,
    retry as retryRoute,
} from '@/routes/admin/models/builder';
import type {
    BuilderModel,
    FieldTypeDescriptor,
    ModelSchemaJson,
    SavePreview,
} from '@/types/schema';

const props = defineProps<{
    model: { id: number; schema_rev: number };
    fieldTypes: FieldTypeDescriptor[];
    schema: ModelSchemaJson;
    states: FieldStates;
    otherSlugs: string[];
    models: BuilderModel[];
    preview?: SavePreview | null;
    /** Set while a save that stopped partway blocks saving this model. */
    unfinished: { error: string } | null;
}>();

const builder = useModelBuilder(props.schema, () => props.fieldTypes);

useLeaveGuard(builder.isDirty);

watchEffect(() => {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Models', href: index() },
            {
                title: builder.schema.value.model.label,
                href: builderPage(props.model),
            },
        ],
    });
});

const announcement = ref('');

async function announce(message: string) {
    // Clear first so repeating the same message is still read out.
    announcement.value = '';
    await nextTick();
    announcement.value = message;
}

const rev = ref(props.model.schema_rev);

// Refreshed by each save's response and by the poll below.
const states = computed(() => props.states);

/**
 * States that end on their own once the tick does its work. "waiting"
 * isn't one: saves run in the request, so a lasting "waiting" is a save
 * that stopped partway (the banner below), and polling would never end.
 */
const WORKING = ['indexing', 'renaming', 'retyping', 'deleting'];

const working = computed(() =>
    Object.values(states.value).some((state) => WORKING.includes(state)),
);

const poll = usePoll(5000, { only: ['states'] }, { autoStart: false });

watch(working, (isWorking) => (isWorking ? poll.start() : poll.stop()), {
    immediate: true,
});

provideBuilder({
    builder,
    announce: (message) => void announce(message),
    states,
    modelId: props.model.id,
    rev,
    otherSlugs: props.otherSlugs,
    models: props.models,
});

const tab = ref('build');
const saveDialogOpen = ref(false);

const retrying = ref(false);
const dropDialogOpen = ref(false);
const dropping = ref(false);

// The schema and revision number are read once, so the page is built again
// when the stopped save is gone. While it remains, what was typed stays.
const keepWhileUnfinished = (page: { props: Record<string, unknown> }) =>
    page.props.unfinished !== null;

function dropRest() {
    router.post(
        abandonRoute(props.model.id).url,
        {},
        {
            preserveState: keepWhileUnfinished,
            onStart: () => {
                dropping.value = true;
            },
            onFinish: () => {
                dropping.value = false;
                dropDialogOpen.value = false;
            },
        },
    );
}

/**
 * Runs the rest of the stopped save. The server redirects back here, so
 * the builder reloads with the schema as it now stands.
 */
function finishSave() {
    router.post(
        retryRoute(props.model.id).url,
        {},
        {
            preserveState: keepWhileUnfinished,
            onStart: () => {
                retrying.value = true;
            },
            onFinish: () => {
                retrying.value = false;
            },
        },
    );
}
</script>

<template>
    <Head :title="`Fields of ${builder.schema.value.model.label}`" />

    <PageBody class="@container">
        <PageHeader
            :title="builder.schema.value.model.label"
            description="Build the form editors fill in for each entry."
        >
            <template #badge>
                <Badge
                    v-if="builder.isDirty.value"
                    variant="secondary"
                    class="font-normal"
                >
                    Unsaved changes
                </Badge>
            </template>
            <template #actions>
                <SuggestFields />
                <Button
                    :disabled="!builder.isDirty.value || unfinished !== null"
                    @click="saveDialogOpen = true"
                >
                    <Save /> Save changes
                </Button>
            </template>
        </PageHeader>

        <Alert v-if="unfinished" variant="destructive">
            <AlertTriangle />
            <AlertTitle>The last save stopped partway</AlertTitle>
            <AlertDescription>
                <p>{{ unfinished.error }}</p>
                <p>
                    Saving is paused for this model until it finishes. Finishing
                    reloads the builder with the saved version.
                </p>
                <Button
                    variant="outline"
                    size="sm"
                    class="mt-2"
                    :disabled="retrying"
                    @click="finishSave"
                >
                    <Spinner v-if="retrying" />
                    Finish the save
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    class="mt-2"
                    :disabled="retrying || dropping"
                    @click="dropDialogOpen = true"
                >
                    Drop the rest
                </Button>
            </AlertDescription>
        </Alert>

        <Dialog v-model:open="dropDialogOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Drop the rest of this save?</DialogTitle>
                    <DialogDescription>
                        What was already applied stays. The rest of that save is
                        dropped, and you can make those changes again.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="secondary" @click="dropDialogOpen = false">
                        Cancel
                    </Button>
                    <Button :disabled="dropping" @click="dropRest">
                        <Spinner v-if="dropping" />
                        Drop the rest
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Tabs v-model="tab" class="gap-4">
            <TabsList>
                <TabsTrigger value="build" class="px-3">
                    <Hammer /> Build
                </TabsTrigger>
                <TabsTrigger value="preview" class="px-3">
                    <Eye /> Preview
                </TabsTrigger>
                <TabsTrigger value="json" class="px-3">
                    <Braces /> JSON
                </TabsTrigger>
            </TabsList>

            <TabsContent value="build">
                <div
                    class="grid items-start gap-4 @3xl:grid-cols-[minmax(0,1fr)_18rem] @5xl:grid-cols-[13rem_minmax(0,1fr)_20rem]"
                >
                    <aside
                        class="rounded-xl border bg-card p-3 @3xl:col-span-2 @5xl:sticky @5xl:top-[4.5rem] @5xl:col-span-1 @5xl:max-h-[calc(100svh-6rem)] @5xl:overflow-y-auto"
                    >
                        <BuilderPalette :field-types="fieldTypes" />
                    </aside>

                    <section
                        aria-label="Form layout"
                        class="@container min-w-0"
                    >
                        <BuilderCanvas />
                    </section>

                    <aside
                        aria-label="Settings"
                        class="rounded-xl border bg-card p-4 @3xl:sticky @3xl:top-[4.5rem] @3xl:max-h-[calc(100svh-6rem)] @3xl:overflow-y-auto"
                    >
                        <FieldInspector
                            v-if="builder.selectedField.value"
                            :key="builder.selectedField.value.uuid"
                            :field="builder.selectedField.value"
                            :field-types="fieldTypes"
                        />
                        <BlockInspector
                            v-else-if="builder.selectedBlock.value"
                            :key="builder.selectedBlock.value.id"
                            :block="builder.selectedBlock.value"
                        />
                        <ModelInspector v-else />
                    </aside>
                </div>
            </TabsContent>

            <TabsContent value="preview">
                <div class="@container rounded-xl border bg-card p-4 @xl:p-6">
                    <FormPreview :schema="builder.schema.value" />
                </div>
            </TabsContent>

            <TabsContent value="json">
                <div class="rounded-xl border bg-card p-4">
                    <JsonEditor />
                </div>
            </TabsContent>
        </Tabs>

        <SaveDialog v-model:open="saveDialogOpen" :preview="preview" />

        <div aria-live="polite" aria-atomic="true" class="sr-only">
            {{ announcement }}
        </div>
    </PageBody>
</template>
