<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, History, RotateCcw } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import DeleteHistory from '@/components/entries/DeleteHistory.vue';
import FieldChangeView from '@/components/entries/FieldChangeView.vue';
import HistoryLimits from '@/components/entries/HistoryLimits.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { valueText } from '@/fields/display';
import { entryChanges } from '@/lib/entryDiff';
import { authorName, listVersions, readVersion } from '@/lib/entryVersions';
import type {
    KeptReason,
    VersionDetail,
    VersionLimits,
    VersionRow,
} from '@/lib/entryVersions';
import { relativeTime } from '@/lib/time';
import { restore } from '@/routes/admin/models/entries/versions';
import type {
    BlockTypeJson,
    FieldSpecJson,
    ModelSchemaJson,
} from '@/types/schema';

/**
 * The History button of the entry page and the panel it opens: the versions
 * beside what one of them changed, or what going back to it would change.
 * On a phone the two take turns.
 */
const props = defineProps<{
    modelId: number;
    entryId: number;
    schema: ModelSchemaJson;
    /** Whether the form holds changes that a restore would drop. */
    unsaved: boolean;
}>();

const open = ref(false);
const rows = ref<VersionRow[]>([]);
const next = ref<number | null>(null);
const limits = ref<VersionLimits | null>(null);
const loading = ref(false);
/** How many older versions this account may delete. */
const deletable = ref(0);
const failed = ref(false);

const chosen = ref<number | null>(null);
const detail = ref<VersionDetail | null>(null);
const detailFailed = ref(false);
/** Whether a phone shows the comparison instead of the list. */
const reading = ref(false);
const against = ref<'before' | 'now'>('before');
const restoring = ref(false);

let request = 0;

function startOver() {
    request++;
    rows.value = [];
    next.value = null;
    chosen.value = null;
    detail.value = null;
    reading.value = false;
    deletable.value = 0;

    if (open.value) {
        void load();
    }
}

watch(open, startOver);

async function load(more = false) {
    const id = request;
    loading.value = true;
    failed.value = false;

    try {
        const page = await listVersions(
            props.modelId,
            props.entryId,
            more ? (next.value ?? undefined) : undefined,
        );

        // Closed, or closed and opened again, while this was on its way.
        if (id !== request) {
            return;
        }

        rows.value = more ? [...rows.value, ...page.data] : page.data;
        next.value = page.next;
        limits.value = page.limits;
        deletable.value = page.deletable;

        if (!more && rows.value.length > 0) {
            void choose(rows.value[0].version);
        }
    } catch {
        failed.value = id === request;
    } finally {
        if (id === request) {
            loading.value = false;
        }
    }
}

async function choose(version: number) {
    chosen.value = version;
    detail.value = null;
    detailFailed.value = false;
    against.value = 'before';

    try {
        const answer = await readVersion(props.modelId, props.entryId, version);

        // Another version may have been picked before this one answered.
        if (chosen.value === version) {
            detail.value = answer;
            // With nothing before it to compare, the entry now is what is left.
            against.value =
                answer.before === null && version > 1 && !isLatest(answer)
                    ? 'now'
                    : 'before';
        }
    } catch {
        detailFailed.value = chosen.value === version;
    }
}

function read(version: number) {
    reading.value = true;

    if (chosen.value !== version || detailFailed.value) {
        void choose(version);
    }
}

const isLatest = (version: VersionDetail) => version.version === version.latest;

const page = usePage();

/** What names the blocks in a comparison. */
const blockTypes = () => page.props.blockTypes as BlockTypeJson[] | undefined;

const changes = computed(() => {
    const version = detail.value;

    if (version === null) {
        return [];
    }

    return against.value === 'before'
        ? entryChanges(
              props.schema.fields,
              version.before ?? {},
              version.values,
              { ...version, blockTypes: blockTypes() },
          )
        : entryChanges(
              props.schema.fields.filter(
                  (field) => version.kept[field.key] === undefined,
              ),
              version.now,
              version.values,
              { ...version, blockTypes: blockTypes() },
          );
});

/** Without it the comparison would call every field new. */
const beforeIsGone = computed(
    () =>
        detail.value !== null &&
        detail.value.before === null &&
        detail.value.version > 1 &&
        against.value === 'before',
);

const REASONS: Record<KeptReason, string> = {
    added: 'was added after this version',
    hidden: 'links to entries you may not see',
    published: 'decides whether visitors see the entry',
    refused: "can't take its old value any more",
};

const kept = computed(() =>
    against.value === 'now' && detail.value !== null
        ? props.schema.fields
              .filter((field) => detail.value?.kept[field.key] !== undefined)
              .map((field) => ({
                  label: field.label,
                  reason: REASONS[detail.value!.kept[field.key]],
              }))
        : [],
);

/** Values in fields the model no longer has, by the label they had. */
const removed = computed(() =>
    (detail.value?.removed ?? []).map(({ label, type, value }) => ({
        label,
        text: valueText({ type, label, settings: {} } as FieldSpecJson, value, {
            files: detail.value?.files,
            blockTypes: blockTypes(),
        }),
    })),
);

const when = (row: VersionRow) =>
    row.saved_at === null
        ? 'Before history was kept'
        : relativeTime(row.saved_at);

const exactly = (row: VersionRow) =>
    row.saved_at === null ? undefined : new Date(row.saved_at).toLocaleString();

function restoreVersion() {
    if (detail.value === null) {
        return;
    }

    restoring.value = true;

    router.post(
        restore({
            model: props.modelId,
            entry: props.entryId,
            version: detail.value.version,
        }).url,
        { current: detail.value.latest },
        {
            // The form starts over from the restored values.
            preserveState: false,
            onFinish: () => (restoring.value = false),
        },
    );
}
</script>

<template>
    <Sheet v-model:open="open">
        <SheetTrigger as-child>
            <Button variant="outline">
                <History />
                History
            </Button>
        </SheetTrigger>

        <SheetContent class="w-full gap-0 sm:w-[90vw] sm:max-w-4xl">
            <SheetHeader class="border-b pr-12">
                <SheetTitle>History</SheetTitle>
                <SheetDescription>
                    Every save keeps the version before it. Restoring one saves
                    it again as the newest, so nothing is lost.
                </SheetDescription>
            </SheetHeader>

            <div class="grid min-h-0 flex-1 md:grid-cols-[17rem_1fr]">
                <div
                    class="flex min-h-0 flex-col md:flex md:border-r"
                    :class="{ hidden: reading }"
                >
                    <ol class="min-h-0 flex-1 overflow-y-auto p-2">
                        <li v-for="row in rows" :key="row.version">
                            <button
                                type="button"
                                class="grid w-full gap-0.5 rounded-md px-3 py-2 text-left text-sm outline-none hover:bg-accent/50 focus-visible:ring-[3px] focus-visible:ring-ring/50 md:aria-[current=true]:bg-accent"
                                :aria-current="chosen === row.version"
                                @click="read(row.version)"
                            >
                                <span class="flex justify-between gap-2">
                                    <span class="truncate font-medium">{{
                                        authorName(row.saved_by)
                                    }}</span>
                                    <span
                                        class="shrink-0 text-xs text-muted-foreground"
                                    >
                                        {{
                                            row.latest
                                                ? 'Now'
                                                : `Version ${row.version}`
                                        }}
                                    </span>
                                </span>
                                <span
                                    class="text-xs text-muted-foreground"
                                    :title="exactly(row)"
                                    >{{ when(row) }}</span
                                >
                                <span
                                    v-if="row.changed.length > 0"
                                    class="truncate text-xs text-muted-foreground"
                                    >{{ row.changed.join(', ') }}</span
                                >
                                <span
                                    v-else-if="
                                        row.version === 1 &&
                                        row.saved_at !== null
                                    "
                                    class="text-xs text-muted-foreground"
                                    >Created the entry</span
                                >
                            </button>
                        </li>
                        <li
                            v-if="loading"
                            class="flex justify-center py-4"
                            aria-label="Loading"
                        >
                            <Spinner />
                        </li>
                        <li
                            v-else-if="failed"
                            role="alert"
                            class="grid justify-items-start gap-2 px-3 py-2 text-sm"
                        >
                            The history couldn't be loaded.
                            <Button
                                size="sm"
                                variant="outline"
                                @click="load(rows.length > 0)"
                            >
                                Try again
                            </Button>
                        </li>
                        <li v-else-if="next !== null" class="px-3 py-2">
                            <Button
                                size="sm"
                                variant="outline"
                                @click="load(true)"
                            >
                                Show older versions
                            </Button>
                        </li>
                    </ol>
                    <div v-if="deletable > 0" class="border-t p-2">
                        <DeleteHistory
                            :model-id="modelId"
                            :entry-id="entryId"
                            :count="deletable"
                            @deleted="startOver"
                        />
                    </div>
                    <div v-if="limits" class="border-t p-4">
                        <HistoryLimits v-model="limits" />
                    </div>
                </div>

                <div
                    class="min-h-0 flex-col md:flex"
                    :class="reading ? 'flex' : 'hidden'"
                >
                    <div class="border-b p-2 md:hidden">
                        <Button
                            size="sm"
                            variant="ghost"
                            @click="reading = false"
                        >
                            <ArrowLeft />
                            All versions
                        </Button>
                    </div>

                    <div
                        v-if="detailFailed"
                        role="alert"
                        class="grid justify-items-start gap-2 p-4 text-sm"
                    >
                        This version couldn't be loaded. It may have been
                        removed.
                        <Button
                            v-if="chosen !== null"
                            size="sm"
                            variant="outline"
                            @click="choose(chosen)"
                        >
                            Try again
                        </Button>
                    </div>
                    <div
                        v-else-if="detail === null"
                        class="flex justify-center p-8"
                    >
                        <Spinner v-if="chosen !== null" />
                    </div>

                    <template v-else>
                        <div
                            v-if="!isLatest(detail)"
                            class="flex flex-wrap gap-1 border-b p-2"
                            role="group"
                            aria-label="What to compare"
                        >
                            <Button
                                size="sm"
                                :variant="
                                    against === 'before' ? 'secondary' : 'ghost'
                                "
                                :aria-pressed="against === 'before'"
                                @click="against = 'before'"
                            >
                                What it changed
                            </Button>
                            <Button
                                size="sm"
                                :variant="
                                    against === 'now' ? 'secondary' : 'ghost'
                                "
                                :aria-pressed="against === 'now'"
                                @click="against = 'now'"
                            >
                                What restoring would change
                            </Button>
                        </div>

                        <div
                            class="grid min-h-0 flex-1 content-start gap-6 overflow-y-auto p-4"
                        >
                            <p
                                v-if="beforeIsGone"
                                class="text-sm text-muted-foreground"
                            >
                                The version before this one is no longer kept,
                                so there is nothing to compare it with.
                            </p>
                            <template v-else>
                                <FieldChangeView
                                    v-for="change in changes"
                                    :key="change.field.uuid"
                                    :change="change"
                                />
                                <p
                                    v-if="changes.length === 0"
                                    class="text-sm text-muted-foreground"
                                >
                                    {{
                                        against === 'now'
                                            ? 'Restoring this version would change nothing.'
                                            : 'No field that still exists was changed.'
                                    }}
                                </p>
                            </template>

                            <div
                                v-if="kept.length > 0"
                                class="space-y-1 text-sm text-muted-foreground"
                            >
                                <p>Restoring leaves these as they are now.</p>
                                <ul class="list-disc pl-5">
                                    <li
                                        v-for="field in kept"
                                        :key="field.label"
                                    >
                                        {{ field.label }}, which
                                        {{ field.reason }}
                                    </li>
                                </ul>
                            </div>

                            <div
                                v-if="removed.length > 0"
                                class="grid gap-2 border-t pt-4 text-sm"
                            >
                                <p class="text-muted-foreground">
                                    This version also held values in fields the
                                    model no longer has.
                                </p>
                                <dl
                                    v-for="(field, index) in removed"
                                    :key="index"
                                >
                                    <dt class="font-medium">
                                        {{ field.label }}
                                    </dt>
                                    <dd class="break-words whitespace-pre-wrap">
                                        {{ field.text }}
                                    </dd>
                                </dl>
                            </div>
                        </div>

                        <div
                            v-if="detail.may_restore"
                            class="flex flex-wrap items-center gap-3 border-t p-4"
                        >
                            <Button
                                :disabled="restoring"
                                @click="restoreVersion"
                            >
                                <Spinner v-if="restoring" />
                                <RotateCcw v-else />
                                Restore this version
                            </Button>
                            <p v-if="unsaved" class="text-sm text-destructive">
                                Your unsaved changes in the form will be lost.
                            </p>
                        </div>
                        <p
                            v-else-if="detail.refused"
                            class="border-t p-4 text-sm text-muted-foreground"
                        >
                            {{ detail.refused }}
                        </p>
                    </template>
                </div>
            </div>
        </SheetContent>
    </Sheet>
</template>
