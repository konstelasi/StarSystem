<script setup lang="ts">
import { Head, Link, router, setLayoutProps, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Blocks,
    Copy,
    FileText,
    PlusCircle,
    RotateCcw,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import DeleteEntryDialog from '@/components/entries/DeleteEntryDialog.vue';
import EntriesLeft from '@/components/entries/EntriesLeft.vue';
import EntryBulkBar from '@/components/entries/EntryBulkBar.vue';
import EntryListFilters from '@/components/entries/EntryListFilters.vue';
import HookSlot from '@/components/HookSlot.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import SortButton from '@/components/SortButton.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { cellText, EMPTY_CELL } from '@/fields/display';
import { relativeTime } from '@/lib/time';
import { builder, index as models } from '@/routes/admin/models';
import {
    create,
    edit,
    index,
    restore,
    trash,
} from '@/routes/admin/models/entries';
import { store as moveToTrash } from '@/routes/admin/models/entries/trash';
import type { EntryFilters, FilterValues, LeftEntries } from '@/types/entries';
import type { FieldSpecJson, LinkLabel } from '@/types/schema';

type EntryRow = {
    id: number;
    /** Sent back when publishing, so a change made since is not missed. */
    version: number;
    values: Record<string, unknown>;
    /** Names of the files this row's file columns point at, by uuid. */
    file_names: Record<string, string>;
    /** How the entries this row links to read, by field key, then entry id. */
    links: Record<string, Record<string, LinkLabel>>;
    /** What a module's field type shows, by field key. */
    texts: Record<string, string>;
    created_at: string;
    trashed_at: string | null;
    /** Who made it: a name, a former member, or unknown for an old entry. */
    author: { state: 'known' | 'former' | 'unknown'; name: string | null };
    /** What this account may do to this one entry. */
    can: { update: boolean; trash: boolean; restore: boolean; delete: boolean };
    /** Null where the model has no drafts to tell apart, and in the trash. */
    state: 'draft' | 'published' | null;
};

const props = defineProps<{
    model: { id: number; label: string };
    /** The model's active entries, or its trash. */
    view: 'active' | 'trash';
    /** The list's fields, as full specs so each value shows by its type. */
    columns: FieldSpecJson[];
    entries: EntryRow[];
    /** Whether the list is only the signed-in account's own entries. */
    mine: boolean;
    filters: EntryFilters;
    /** A field or `created_at`, with a minus in front for descending. */
    sort: string;
    /** The keys of the fields the list can be ordered by. */
    sortable: string[];
    nextCursor: string | null;
    /** How long an entry stays in the trash before it is deleted for good. */
    trashDays: number;
    /** False until the model has fields, so there's nothing to fill in. */
    hasFields: boolean;
}>();

const { can } = useAbilities();

const inTrash = computed(() => props.view === 'trash');

const showsState = computed(() => !inTrash.value && props.filters.hasState);

const loadingMore = ref(false);

/**
 * Appends the next page: the server sends `entries` as a merge prop. The
 * URL stays the same, so reloading the page starts from the newest again.
 */
function loadMore() {
    router.reload({
        data: { cursor: props.nextCursor },
        only: ['entries', 'nextCursor'],
        preserveUrl: true,
        onStart: () => {
            loadingMore.value = true;
        },
        onFinish: () => {
            loadingMore.value = false;
        },
    });
}

/** The order a list has when its address names none. */
const NEWEST = '-created_at';

/** Reads the list again, with its filters and order kept in its address. */
function show(next: {
    mine?: boolean;
    values?: FilterValues;
    state?: string | null;
    sort?: string;
}) {
    const mine = next.mine ?? props.mine;
    const values = next.values ?? props.filters.values;
    const state = next.state === undefined ? props.filters.state : next.state;
    const sort = next.sort ?? props.sort;

    router.get(
        (inTrash.value ? trash(props.model.id) : index(props.model.id)).url,
        {
            ...(mine ? { mine: 1 } : {}),
            ...(state ? { state } : {}),
            ...(Object.keys(values).length ? { f: values } : {}),
            ...(sort === NEWEST ? {} : { sort }),
        },
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

const filtered = computed(
    () =>
        Object.keys(props.filters.values).length > 0 ||
        props.filters.state !== null,
);

/** How the list words who made an entry. */
function authorText(author: EntryRow['author']): string {
    if (author.state === 'known') {
        return author.name ?? '';
    }

    return author.state === 'former' ? 'Former member' : 'Unknown';
}

/** The entry whose action is running, to disable its buttons. */
const busy = ref<number | null>(null);

function post(url: string, entryId: number) {
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onStart: () => {
                busy.value = entryId;
            },
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}

/** As many as the server takes at once, which is one page of the list. */
const MOST_SELECTED = 50;

const selected = ref<number[]>([]);

/** Whether this account may put the entry online or take it offline. */
const maySetState = (entry: EntryRow) =>
    showsState.value &&
    entry.can.update &&
    can('entries.publish', props.model.id);

const selectable = computed(() =>
    props.entries.filter((entry) =>
        inTrash.value
            ? entry.can.restore || entry.can.delete
            : entry.can.trash || maySetState(entry),
    ),
);

const ticked = computed(() =>
    selectable.value.filter((entry) => selected.value.includes(entry.id)),
);

const full = computed(() => ticked.value.length >= MOST_SELECTED);

const tickedIn = (state: EntryRow['state']) =>
    ticked.value.filter((entry) => maySetState(entry) && entry.state === state)
        .length;

/** What publishing several left as it was, until it is closed. */
const left = ref<LeftEntries | null>(null);
const page = usePage();

watch(
    () => page.flash,
    (flash) => {
        const sent = (flash as { left?: LeftEntries } | undefined)?.left;

        if (sent) {
            left.value = sent;
        }
    },
    { immediate: true },
);

// Compared as one text, since a reload brings the same filters as new objects.
watch(
    () =>
        JSON.stringify([
            props.model.id,
            props.view,
            props.mine,
            props.sort,
            props.filters,
        ]),
    () => (left.value = null),
);

const allTicked = computed(
    () =>
        ticked.value.length > 0 &&
        ticked.value.length ===
            Math.min(selectable.value.length, MOST_SELECTED),
);

function toggle(id: number, on: boolean) {
    selected.value = on
        ? [...selected.value, id]
        : selected.value.filter((chosen) => chosen !== id);
}

function toggleAll(on: boolean) {
    selected.value = on
        ? selectable.value.slice(0, MOST_SELECTED).map((entry) => entry.id)
        : [];
}

// A tick on a row that is no longer on the screen would act unseen.
watch(
    () => [props.view, props.mine, props.sort, JSON.stringify(props.filters)],
    () => (selected.value = []),
);

setLayoutProps({
    breadcrumbs: [
        // The list of models is closed to roles that only write entries.
        ...(can('models.view') ? [{ title: 'Models', href: models() }] : []),
        { title: props.model.label, href: index(props.model.id) },
        ...(props.view === 'trash'
            ? [{ title: 'Trash', href: trash(props.model.id) }]
            : []),
    ],
});

const formatTime = (iso: string) => new Date(iso).toLocaleString();

const description = computed(() =>
    props.view === 'trash'
        ? `Entries moved out of ${props.model.label}. Restore one to use it again. Entries in the trash are deleted for good after ${props.trashDays} days.`
        : 'The entries in this model.',
);

/** How the delete dialog names an entry: its first column, if it has one. */
function entryName(entry: EntryRow): string | null {
    const first = props.columns[0];
    const shown = first ? cell(entry, first) : EMPTY_CELL;

    return shown === EMPTY_CELL ? null : shown;
}

/** What the buttons of a row say they act on. */
const rowName = (entry: EntryRow) => entryName(entry) ?? `entry ${entry.id}`;

function cell(entry: EntryRow, column: FieldSpecJson): string {
    return cellText(column, entry.values[column.key], {
        files: entry.file_names,
        links: entry.links[column.key],
        text: entry.texts[column.key],
    });
}

/** Whether a cell has no value, so the list can show it muted. */
function isEmpty(entry: EntryRow, column: FieldSpecJson): boolean {
    return cell(entry, column) === EMPTY_CELL;
}

/** A color cell's swatch, when the value is a color at all. */
function swatch(entry: EntryRow, column: FieldSpecJson): string | null {
    const value = entry.values[column.key];

    return column.type === 'color' &&
        typeof value === 'string' &&
        /^#[0-9a-f]{3,8}$/i.test(value)
        ? value
        : null;
}
</script>

<template>
    <Head :title="inTrash ? `Trash of ${model.label}` : model.label" />

    <PageBody>
        <PageHeader :title="inTrash ? 'Trash' : model.label" :description>
            <template #actions>
                <Button v-if="inTrash" variant="secondary" as-child>
                    <Link :href="index(model.id)">
                        <ArrowLeft />
                        Back to entries
                    </Link>
                </Button>
                <template v-else-if="hasFields">
                    <Button variant="ghost" as-child>
                        <Link :href="trash(model.id)">
                            <Trash2 />
                            Trash
                        </Link>
                    </Button>
                    <Button v-if="can('entries.create', model.id)" as-child>
                        <Link :href="create(model.id)">
                            <PlusCircle />
                            New entry
                        </Link>
                    </Button>
                </template>
            </template>
        </PageHeader>

        <div v-if="hasFields" class="flex flex-wrap items-center gap-1">
            <Button
                size="sm"
                :variant="mine ? 'ghost' : 'secondary'"
                @click="show({ mine: false })"
            >
                {{ inTrash ? 'Everything in the trash' : 'All entries' }}
            </Button>
            <Button
                size="sm"
                :variant="mine ? 'secondary' : 'ghost'"
                @click="show({ mine: true })"
            >
                Only mine
            </Button>
            <EntryListFilters
                :filters="filters"
                @apply="(values, state) => show({ values, state })"
            />
            <!-- The trash has no creation column to click back to. -->
            <Button
                v-if="inTrash && sort !== NEWEST"
                size="sm"
                variant="ghost"
                @click="show({ sort: NEWEST })"
            >
                Newest first
            </Button>
        </div>

        <EntryBulkBar
            v-if="ticked.length > 0"
            :model-id="model.id"
            :entries="ticked.map(({ id, version }) => ({ id, version }))"
            :in-trash="inTrash"
            :may-restore="ticked.some((entry) => entry.can.restore)"
            :may-delete="ticked.some((entry) => entry.can.delete)"
            :may-trash="ticked.some((entry) => entry.can.trash)"
            :drafts="tickedIn('draft')"
            :online="tickedIn('published')"
            @start="left = null"
            @clear="selected = []"
        />
        <EntriesLeft v-if="left" :left="left" @close="left = null" />
        <HookSlot name="entry_list" />

        <Card v-if="!hasFields && !inTrash">
            <CardHeader class="items-center text-center">
                <Blocks class="size-8 text-muted-foreground" />
                <CardTitle>This model has no fields yet</CardTitle>
                <CardDescription>
                    Entries are filled in through the model's fields. Add some
                    first.
                </CardDescription>
                <Button
                    v-if="can('models.update', model.id)"
                    as-child
                    class="mt-2"
                >
                    <Link :href="builder(model.id)"
                        >Add fields in the builder</Link
                    >
                </Button>
            </CardHeader>
        </Card>

        <Card v-else-if="entries.length === 0 && !nextCursor">
            <CardHeader class="items-center text-center">
                <component
                    :is="inTrash ? Trash2 : FileText"
                    class="size-8 text-muted-foreground"
                />
                <CardTitle>
                    {{
                        filtered
                            ? 'No entry matches these filters'
                            : mine
                              ? 'None of these are yours'
                              : inTrash
                                ? 'The trash is empty'
                                : 'No entries yet'
                    }}
                </CardTitle>
                <Button
                    v-if="filtered"
                    variant="outline"
                    class="mt-2"
                    @click="show({ values: {}, state: null })"
                >
                    Clear filters
                </Button>
                <CardDescription v-else-if="mine">
                    Show all entries to see what others have made.
                </CardDescription>
                <CardDescription v-else-if="!inTrash">
                    Create the first one to get started.
                </CardDescription>
            </CardHeader>
        </Card>

        <div
            v-else-if="entries.length > 0"
            class="data-table rounded-lg border"
        >
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th v-if="selectable.length > 0" class="w-0 px-4 py-2">
                            <Checkbox
                                :model-value="allTicked"
                                :aria-label="
                                    selectable.length > MOST_SELECTED
                                        ? `Select the first ${MOST_SELECTED} entries`
                                        : 'Select all entries'
                                "
                                @update:model-value="
                                    (on) => toggleAll(on === true)
                                "
                            />
                        </th>
                        <th
                            v-for="(column, position) in columns"
                            :key="column.key"
                            class="px-4 py-2"
                            :class="{ 'max-sm:hidden': position > 0 }"
                        >
                            <SortButton
                                v-if="sortable.includes(column.key)"
                                :label="column.label"
                                :column="column.key"
                                :sort="sort"
                                @sort="(value) => show({ sort: value })"
                            />
                            <template v-else>{{ column.label }}</template>
                        </th>
                        <th v-if="showsState" class="px-4 py-2">State</th>
                        <th class="px-4 py-2 max-md:hidden">Made by</th>
                        <th class="px-4 py-2 max-sm:hidden">
                            <template v-if="inTrash">Trashed</template>
                            <SortButton
                                v-else
                                label="Created"
                                column="created_at"
                                :sort="sort"
                                @sort="(value) => show({ sort: value })"
                            />
                        </th>
                        <th class="px-4 py-2">
                            <span class="sr-only">Actions</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="entry in entries"
                        :key="entry.id"
                        class="align-top"
                    >
                        <td v-if="selectable.length > 0" class="px-4 py-2">
                            <Checkbox
                                v-if="selectable.includes(entry)"
                                :model-value="selected.includes(entry.id)"
                                :disabled="full && !selected.includes(entry.id)"
                                :aria-label="`Select ${rowName(entry)}`"
                                @update:model-value="
                                    (on) => toggle(entry.id, on === true)
                                "
                            />
                        </td>
                        <td
                            v-for="(column, position) in columns"
                            :key="column.key"
                            class="px-4 py-2"
                            :class="{ 'max-sm:hidden': position > 0 }"
                        >
                            <span
                                v-if="swatch(entry, column)"
                                class="mr-1.5 inline-block size-3 rounded-sm border align-[-0.1em]"
                                :style="{
                                    backgroundColor: swatch(entry, column)!,
                                }"
                                aria-hidden="true"
                            />
                            <Link
                                v-if="position === 0 && !inTrash"
                                :href="
                                    edit({ model: model.id, entry: entry.id })
                                "
                                class="font-medium underline-offset-4 hover:underline"
                                :class="{
                                    'text-muted-foreground': isEmpty(
                                        entry,
                                        column,
                                    ),
                                }"
                            >
                                {{ cell(entry, column) }}
                            </Link>
                            <span
                                v-else
                                :class="{
                                    'text-muted-foreground': isEmpty(
                                        entry,
                                        column,
                                    ),
                                }"
                            >
                                {{ cell(entry, column) }}
                            </span>
                        </td>
                        <td v-if="showsState" class="px-4 py-2">
                            <Badge
                                v-if="entry.state"
                                :variant="
                                    entry.state === 'published'
                                        ? 'secondary'
                                        : 'outline'
                                "
                            >
                                {{
                                    entry.state === 'published'
                                        ? 'Published'
                                        : 'Draft'
                                }}
                            </Badge>
                        </td>
                        <td
                            class="px-4 py-2 whitespace-nowrap max-md:hidden"
                            :class="{
                                'text-muted-foreground':
                                    entry.author.state !== 'known',
                            }"
                        >
                            {{ authorText(entry.author) }}
                        </td>
                        <td class="px-4 py-2 whitespace-nowrap max-sm:hidden">
                            <template v-if="inTrash && entry.trashed_at">
                                <span :title="formatTime(entry.trashed_at)">
                                    {{ relativeTime(entry.trashed_at) }}
                                </span>
                            </template>
                            <template v-else>
                                {{ formatTime(entry.created_at) }}
                            </template>
                        </td>
                        <td class="px-4 py-1 text-right whitespace-nowrap">
                            <template v-if="inTrash">
                                <Button
                                    v-if="entry.can.restore"
                                    variant="ghost"
                                    size="sm"
                                    :disabled="busy === entry.id"
                                    :aria-label="`Restore ${rowName(entry)}`"
                                    @click="
                                        post(
                                            restore({
                                                model: model.id,
                                                entry: entry.id,
                                            }).url,
                                            entry.id,
                                        )
                                    "
                                >
                                    <RotateCcw />
                                    <span class="max-sm:sr-only">Restore</span>
                                </Button>
                                <DeleteEntryDialog
                                    v-if="entry.can.delete"
                                    :model-id="model.id"
                                    :entry-id="entry.id"
                                    :name="entryName(entry)"
                                />
                            </template>
                            <template v-else>
                                <Button
                                    v-if="can('entries.create', model.id)"
                                    variant="ghost"
                                    size="sm"
                                    as-child
                                >
                                    <Link
                                        :href="
                                            create(model.id, {
                                                query: { copy: entry.id },
                                            })
                                        "
                                        :aria-label="`Make a copy of ${rowName(entry)}`"
                                    >
                                        <Copy />
                                        <span class="max-sm:sr-only"
                                            >Make a copy</span
                                        >
                                    </Link>
                                </Button>
                                <Button
                                    v-if="entry.can.trash"
                                    variant="ghost"
                                    size="sm"
                                    :disabled="busy === entry.id"
                                    :aria-label="`Move ${rowName(entry)} to the trash`"
                                    @click="
                                        post(
                                            moveToTrash({
                                                model: model.id,
                                                entry: entry.id,
                                            }).url,
                                            entry.id,
                                        )
                                    "
                                >
                                    <Trash2 />
                                    <span class="max-sm:sr-only"
                                        >Move to trash</span
                                    >
                                </Button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="nextCursor || loadingMore" class="flex justify-center">
            <Spinner v-if="loadingMore" class="size-5" />
            <Button v-else variant="outline" @click="loadMore">
                Load more
            </Button>
        </div>
    </PageBody>
</template>
