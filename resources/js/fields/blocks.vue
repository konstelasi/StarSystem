<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowUp,
    ChevronRight,
    Copy,
    Ellipsis,
    Eye,
    EyeOff,
    GripVertical,
    Plus,
    Trash2,
} from '@lucide/vue';
import { computed, nextTick, ref, toRaw, useTemplateRef, watch } from 'vue';
import SuggestBlocks from '@/components/ai/SuggestBlocks.vue';
import { useWritingHelp } from '@/components/ai/writingHelpContext';
import WritingHelpInBlock from '@/components/ai/WritingHelpInBlock.vue';
import FieldTypeIcon from '@/components/builder/FieldTypeIcon.vue';
import { useSortable } from '@/components/builder/sortable';
import { useEntryFormContext } from '@/components/entries/entryFormContext';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { rendererFor } from '@/fields';
import FieldShell from '@/fields/parts/FieldShell.vue';
import { numberSetting, stringListSetting } from '@/fields/support';
import type { FieldRendererProps } from '@/fields/support';
import { formValue } from '@/fields/values';
import { useAiHelp } from '@/lib/ai';
import {
    blockField,
    duplicate,
    move,
    needsPicture,
    newBlock,
    readBlocks,
    setHidden,
    suggestedBlocks,
    summary,
} from '@/lib/blocks';
import type { SuggestedBlock } from '@/lib/blocks';
import type { Block, BlockFieldJson, BlockTypeJson } from '@/types/schema';

/**
 * A page as a list of blocks. A closed block is one row and mounts no input,
 * so a long page stays quick. Everything that dragging does has a button.
 */
const props = defineProps<FieldRendererProps>();
const emit = defineEmits<{ 'update:modelValue': [value: Block[]] }>();

const page = usePage();
const types = computed(
    () => (page.props.blockTypes as BlockTypeJson[] | undefined) ?? [],
);
const typeOf = (key: string) => types.value.find((type) => type.key === key);
const labelOf = (block: Block) => typeOf(block.type)?.label ?? block.type;

/**
 * A block's name in its buttons. Its place is added when others share the
 * label, so no two buttons of the page read the same.
 */
function nameOf(block: Block, index: number, after = ''): string {
    const shared = blocks.value.some(
        (other) => other !== block && other.type === block.type,
    );

    return shared
        ? `${labelOf(block)}, block ${index + 1}${after}`
        : labelOf(block);
}

/** What may be added here. */
const offered = computed(() => {
    const allowed = stringListSetting(props.field, 'allowed');

    return types.value.filter(
        (type) =>
            type.offered !== false &&
            (allowed.length === 0 || allowed.includes(type.key)),
    );
});

/** A copy is a new block, which only a type that may be added can have. */
const mayCopy = (block: Block) =>
    offered.value.some((type) => type.key === block.type);

const blocks = computed(() => readBlocks(props.modelValue));
const most = computed(() => numberSetting(props.field, 'max') ?? 50);
const full = computed(() => blocks.value.length >= most.value);

const root = useTemplateRef<HTMLElement>('root');
const list = useTemplateRef<HTMLElement>('list');
const opened = ref(new Set<string>());

/** Read out by screen readers after a change to the list. */
const announcement = ref('');

async function announce(text: string) {
    // Emptied first, so the same words are read again.
    announcement.value = '';
    await nextTick();
    announcement.value = text;
}

function row(id: string): HTMLElement | undefined {
    return Array.from(
        root.value?.querySelectorAll<HTMLElement>('[data-block-id]') ?? [],
    ).find((element) => element.dataset.blockId === id);
}

/** Focuses a part of a block's row once the list has been drawn again. */
async function focusRow(id: string, part: string) {
    await nextTick();
    row(id)?.querySelector<HTMLElement>(`[data-part="${part}"]`)?.focus();
}

/**
 * What the ids on the page are made from. A block's id is only its own within
 * its field, and two fields can hold the same one.
 */
const onPage = (id: string) => `${props.field.uuid}-${id}`;

/**
 * Focuses an input of a block. The formatted text editor is loaded when it is
 * first needed, so it can take a moment to be there.
 */
async function focusInput(blockId: string, key: string) {
    for (let tries = 0; tries < 60; tries++) {
        await nextTick();
        const input = document.getElementById(
            `field-${onPage(blockId)}-${key}`,
        );

        if (input !== null) {
            input.scrollIntoView({ block: 'center' });
            input.focus({ preventScroll: true });

            return;
        }

        await new Promise((resolve) => setTimeout(resolve, 50));
    }
}

/** The block that was removed last, while nothing else changed the list. */
const removed = ref<{ block: Block; index: number; left: string } | null>(null);
const ids = (of: Block[]) => of.map((block) => block.id).join();
const undoable = computed(() =>
    removed.value !== null && removed.value.left === ids(blocks.value)
        ? removed.value
        : null,
);

type Row =
    | { key: string; block: Block; index: number }
    | { key: string; block: null };

const rows = computed<Row[]>(() => {
    const found: Row[] = blocks.value.map((block, index) => ({
        key: block.id,
        block,
        index,
    }));

    if (undoable.value !== null) {
        found.splice(undoable.value.index, 0, {
            key: 'removed',
            block: null,
        });
    }

    return found;
});

function change(next: Block[]) {
    emit('update:modelValue', next);
}

function toggle(id: string) {
    if (!opened.value.delete(id)) {
        opened.value.add(id);
    }
}

/**
 * The attributes of the head of a row. A block of an unknown type can't be
 * opened, so its head is no button. It can still hold the focus.
 */
function head(block: Block) {
    if (typeOf(block.type) === undefined) {
        return { is: 'div', tabindex: -1 };
    }

    const open = opened.value.has(block.id);

    return {
        is: 'button',
        type: 'button',
        'aria-expanded': open,
        'aria-controls': open ? `block-panel-${onPage(block.id)}` : undefined,
        onClick: () => toggle(block.id),
    };
}

function set(id: string, key: string, value: unknown) {
    change(
        blocks.value.map((block) =>
            block.id === id
                ? { ...block, data: { ...block.data, [key]: value } }
                : block,
        ),
    );
}

const shown = (block: Block, field: BlockFieldJson) =>
    formValue(blockField(block.id, field), block.data[field.key]);

/** The model of the entry form, when this account can ask for AI help. */
const help = useWritingHelp();
const aiHelp = useAiHelp();
const suggestFor = computed(() => (aiHelp.value ? help?.model : undefined));

/** The blocks AI help proposed, which hold no picture yet. */
const fromSuggestion = ref(new Set<string>());

function inputFor(block: Block, value: BlockFieldJson) {
    const field = blockField(onPage(block.id), value);

    return fromSuggestion.value.has(block.id) && needsPicture(block, value)
        ? { ...field, helper: 'Choose a picture.' }
        : field;
}

/** The list as AI help filled it, to offer to empty it again. */
const filled = ref<string | null>(null);
const canEmpty = computed(() => filled.value === JSON.stringify(blocks.value));
const filledText = computed(() =>
    blocks.value.length === 1
        ? '1 block was added.'
        : `${blocks.value.length} blocks were added.`,
);
const empty = useTemplateRef<HTMLElement>('empty');

function fill(proposed: SuggestedBlock[]) {
    // Only an empty page is filled, so nothing a person wrote is replaced.
    if (blocks.value.length > 0) {
        return;
    }

    const made = suggestedBlocks(proposed, types.value);

    removed.value = null;
    fromSuggestion.value = new Set(made.map((block) => block.id));
    filled.value = JSON.stringify(made);
    change(made);
    void announce(
        made.length === 1
            ? '1 block was added.'
            : `${made.length} blocks were added.`,
    );
    thenFocus(() => empty.value?.focus());
}

async function emptyAgain() {
    filled.value = null;
    change([]);
    void announce('The added blocks were removed.');
    await nextTick();
    document.getElementById(`field-${props.field.uuid}`)?.focus();
}

function moved(from: number, to: number) {
    const block = blocks.value[from];
    removed.value = null;
    change(move(blocks.value, from, to));
    void announce(
        `${labelOf(block)} is now ${to + 1} of ${blocks.value.length}.`,
    );
}

function step(index: number, by: -1 | 1) {
    const to = index + by;

    if (to < 0 || to >= blocks.value.length) {
        return;
    }

    const { id } = blocks.value[index];
    moved(index, to);
    // The row is moved in the page, which takes the focus off its button.
    void focusRow(id, by < 0 ? 'up' : 'down');
}

useSortable(list, {
    group: { name: props.field.uuid, pull: false, put: false },
    handle: '[data-block-handle]',
    onDrop: ({ id, index }) => {
        const from = blocks.value.findIndex((block) => block.id === id);

        if (from !== -1) {
            moved(from, index);
            void focusRow(id, 'toggle');
        }
    },
});

/** Where the block picked in the dialog goes, or null while it is closed. */
const adding = ref<number | null>(null);

/**
 * A dialog and a menu give the focus back to what opened them as they close.
 * After a choice it belongs on the block instead. It is put there at once,
 * and again when they have closed.
 */
let next: (() => void) | null = null;

function thenFocus(task: () => void) {
    next = task;
    void nextTick(task);
    // A menu that went away with its row may never say that it closed.
    setTimeout(() => {
        if (next === task) {
            next = null;
        }
    }, 1000);
}

function closed(event: Event) {
    if (next !== null) {
        event.preventDefault();
        next();
        next = null;
    }
}

function add(type: BlockTypeJson) {
    const at = adding.value;

    if (at === null || full.value) {
        return;
    }

    const block = newBlock(type, blocks.value);
    const after = [...blocks.value];
    after.splice(at, 0, block);

    removed.value = null;
    opened.value.add(block.id);
    adding.value = null;
    change(after);
    void announce(`${type.label} was added.`);

    const first = type.fields[0];
    thenFocus(() => {
        if (first !== undefined) {
            void focusInput(block.id, first.key);
        }
    });
}

function copy(index: number) {
    const after = duplicate(blocks.value, index);
    const made = after[index + 1];

    removed.value = null;
    change(after);
    void announce(`${labelOf(made)} was duplicated.`);
    thenFocus(() => void focusRow(made.id, 'toggle'));
}

function toggleHidden(block: Block) {
    const hide = !block.hidden;

    change(setHidden(blocks.value, block.id, hide));
    void announce(
        `${labelOf(block)} is ${hide ? 'hidden now' : 'shown again'}.`,
    );
    thenFocus(() => void focusRow(block.id, 'toggle'));
}

const undo = useTemplateRef<HTMLElement[]>('undo');

function remove(index: number) {
    const block = blocks.value[index];
    const after = blocks.value.filter((other) => other !== block);

    removed.value = { block, index, left: ids(after) };
    change(after);
    void announce(`${labelOf(block)} was removed.`);
    thenFocus(() => undo.value?.[0]?.focus());
}

function putBack() {
    const found = undoable.value;

    if (found === null) {
        return;
    }

    const after = [...blocks.value];
    after.splice(found.index, 0, found.block);

    removed.value = null;
    change(after);
    void announce(`${labelOf(found.block)} was put back.`);
    void focusRow(found.block.id, 'toggle');
}

const form = useEntryFormContext();

/**
 * What a refused save said, by block id and then value key, with an empty key
 * for the block as a whole.
 */
const problems = ref<Record<string, Record<string, string>>>({});

watch(
    () => form?.errorsInside.value[props.field.key],
    (inside) => {
        const found: Record<string, Record<string, string>> = {};

        for (const [path, message] of Object.entries(inside ?? {})) {
            const [id, part, key] = path.split('.');
            const block = blocks.value.find((block) => block.id === id);

            if (block !== undefined) {
                (found[block.id] ??= {})[part === 'data' ? (key ?? '') : ''] ??=
                    message;
            }
        }

        problems.value = found;

        const first = blocks.value.find((block) => found[block.id]);

        if (first === undefined || typeOf(first.type) === undefined) {
            return;
        }

        opened.value.add(first.id);

        const wrong = typeOf(first.type)?.fields.find(
            (field) => found[first.id][field.key] !== undefined,
        );

        // Only when no field above this one is waiting for the person, and
        // only once for each refused save.
        if (
            form &&
            wrong !== undefined &&
            form.firstError.value === props.field.key &&
            toRaw(form.focusedInside.value) !== toRaw(inside)
        ) {
            form.focusedInside.value = toRaw(inside) ?? null;
            void focusInput(first.id, wrong.key);
        }
    },
    { immediate: true },
);

// A block clicked in the page shown beside the form opens here.
watch(
    () => form?.wanted.value,
    async (wanted) => {
        if (!form || wanted?.field !== props.field.key) {
            return;
        }

        // Taken, so a tab that is opened again later doesn't take the focus.
        form.wanted.value = null;

        const id = wanted.block;
        const found = blocks.value.find((block) => block.id === id);
        const first = found && typeOf(found.type)?.fields[0];

        if (first !== undefined) {
            opened.value.add(id);
            // The head first, for an input that can't take the focus.
            await focusRow(id, 'toggle');
            await focusInput(id, first.key);
        }
    },
    { immediate: true },
);

/** 44 pixels high for a finger on a phone, smaller beside a mouse. */
const TOUCH = 'h-11 w-11 shrink-0 sm:h-8 sm:w-8';
</script>

<template>
    <FieldShell :field="field" :error="error" label-mode="group">
        <div ref="root" class="grid gap-2">
            <p class="sr-only" role="status">{{ announcement }}</p>

            <div
                v-if="canEmpty"
                class="flex flex-wrap items-center gap-2 rounded-md border border-dashed px-3 py-1 text-sm text-muted-foreground"
            >
                <span>{{ filledText }}</span>
                <button
                    ref="empty"
                    type="button"
                    class="h-11 rounded-sm px-2 font-medium text-foreground underline underline-offset-4 focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none sm:h-8"
                    :class="disabled && 'invisible'"
                    @click="emptyAgain"
                >
                    Undo
                </button>
            </div>

            <ul ref="list" class="grid gap-2">
                <template v-for="entry in rows" :key="entry.key">
                    <li
                        v-if="entry.block === null"
                        class="flex flex-wrap items-center gap-2 rounded-md border border-dashed px-3 py-1 text-sm text-muted-foreground"
                    >
                        <span>{{ labelOf(undoable!.block) }} was removed.</span>
                        <button
                            ref="undo"
                            type="button"
                            class="h-11 rounded-sm px-2 font-medium text-foreground underline underline-offset-4 focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none sm:h-8"
                            :class="disabled && 'invisible'"
                            @click="putBack"
                        >
                            Undo
                        </button>
                    </li>

                    <li
                        v-else
                        data-sortable-item
                        :data-id="entry.block.id"
                        :data-block-id="entry.block.id"
                        class="[&.sortable-ghost]:opacity-50"
                    >
                        <div
                            class="rounded-md border bg-card"
                            :class="[
                                entry.block.hidden && 'border-dashed',
                                problems[entry.block.id] &&
                                    'border-destructive',
                            ]"
                        >
                            <!-- On a phone the buttons go under the head, which
                                 would have no room for its words beside them. -->
                            <div
                                class="flex flex-wrap items-center justify-end gap-1 p-1 sm:flex-nowrap"
                            >
                                <span
                                    v-if="!disabled"
                                    data-block-handle
                                    aria-hidden="true"
                                    class="flex h-11 w-7 shrink-0 cursor-grab touch-none items-center justify-center text-muted-foreground active:cursor-grabbing sm:h-8"
                                >
                                    <GripVertical class="size-4" />
                                </span>

                                <component
                                    v-bind="head(entry.block)"
                                    :is="head(entry.block).is"
                                    data-part="toggle"
                                    class="flex min-h-11 min-w-0 grow basis-[calc(100%-2.25rem)] items-center gap-2 rounded-sm px-1 text-left text-sm focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none sm:min-h-8 sm:basis-0"
                                    :class="
                                        entry.block.hidden &&
                                        'text-muted-foreground'
                                    "
                                >
                                    <ChevronRight
                                        v-if="typeOf(entry.block.type)"
                                        class="size-4 shrink-0 text-muted-foreground transition-transform"
                                        :class="
                                            opened.has(entry.block.id) &&
                                            'rotate-90'
                                        "
                                        aria-hidden="true"
                                    />
                                    <FieldTypeIcon
                                        :name="typeOf(entry.block.type)?.icon"
                                        class="size-4 shrink-0"
                                    />
                                    <span
                                        class="max-w-[60%] shrink-0 truncate font-medium sm:max-w-none"
                                        >{{ labelOf(entry.block) }}</span
                                    >
                                    <span
                                        v-if="entry.block.hidden"
                                        class="shrink-0 rounded-sm bg-muted px-1.5 text-xs font-medium text-foreground"
                                    >
                                        Hidden
                                    </span>
                                    <span
                                        class="truncate text-muted-foreground"
                                    >
                                        {{
                                            summary(
                                                entry.block,
                                                typeOf(entry.block.type),
                                            )
                                        }}
                                    </span>
                                    <template v-if="problems[entry.block.id]">
                                        <span
                                            class="size-2 shrink-0 rounded-full bg-destructive"
                                            aria-hidden="true"
                                        />
                                        <span class="sr-only">
                                            has a problem
                                        </span>
                                    </template>
                                </component>

                                <template v-if="!disabled">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        data-part="up"
                                        :class="[
                                            TOUCH,
                                            entry.index === 0 && 'opacity-40',
                                        ]"
                                        :aria-label="`Move ${nameOf(entry.block, entry.index, ',')} up`"
                                        :aria-disabled="
                                            entry.index === 0 || undefined
                                        "
                                        @click="step(entry.index, -1)"
                                    >
                                        <ArrowUp />
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        data-part="down"
                                        :class="[
                                            TOUCH,
                                            entry.index === blocks.length - 1 &&
                                                'opacity-40',
                                        ]"
                                        :aria-label="`Move ${nameOf(entry.block, entry.index, ',')} down`"
                                        :aria-disabled="
                                            entry.index === blocks.length - 1 ||
                                            undefined
                                        "
                                        @click="step(entry.index, 1)"
                                    >
                                        <ArrowDown />
                                    </Button>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger as-child>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                :class="TOUCH"
                                                :aria-label="`More actions for ${nameOf(entry.block, entry.index)}`"
                                            >
                                                <Ellipsis />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="end"
                                            class="w-40"
                                            @close-auto-focus="closed"
                                        >
                                            <template
                                                v-if="mayCopy(entry.block)"
                                            >
                                                <DropdownMenuItem
                                                    :disabled="full"
                                                    @select="copy(entry.index)"
                                                >
                                                    <Copy /> Duplicate
                                                </DropdownMenuItem>
                                            </template>
                                            <DropdownMenuItem
                                                v-if="typeOf(entry.block.type)"
                                                @select="
                                                    toggleHidden(entry.block)
                                                "
                                            >
                                                <template
                                                    v-if="entry.block.hidden"
                                                >
                                                    <Eye /> Show again
                                                </template>
                                                <template v-else>
                                                    <EyeOff /> Hide for now
                                                </template>
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator
                                                v-if="
                                                    mayCopy(entry.block) ||
                                                    typeOf(entry.block.type)
                                                "
                                            />
                                            <DropdownMenuItem
                                                variant="destructive"
                                                @select="remove(entry.index)"
                                            >
                                                <Trash2 /> Remove
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </template>
                            </div>

                            <p
                                v-if="problems[entry.block.id]?.['']"
                                class="px-3 pb-2 text-sm text-destructive"
                            >
                                {{ problems[entry.block.id][''] }}
                            </p>
                            <p
                                v-if="!typeOf(entry.block.type)"
                                class="px-3 pb-2 text-sm text-muted-foreground"
                            >
                                This kind of block isn't available now. It is
                                kept as it is, and visitors don't see it.
                            </p>

                            <div
                                v-else-if="opened.has(entry.block.id)"
                                :id="`block-panel-${onPage(entry.block.id)}`"
                                class="grid gap-4 border-t px-3 py-3"
                            >
                                <p
                                    v-if="entry.block.hidden"
                                    class="text-sm text-muted-foreground"
                                >
                                    Visitors don't see this block.
                                </p>
                                <WritingHelpInBlock
                                    :field="field.uuid"
                                    :block="entry.block.type"
                                >
                                    <component
                                        :is="rendererFor(value.type)"
                                        v-for="value in typeOf(
                                            entry.block.type,
                                        )!.fields"
                                        :key="value.key"
                                        :field="inputFor(entry.block, value)"
                                        :model-value="shown(entry.block, value)"
                                        :error="
                                            problems[entry.block.id]?.[
                                                value.key
                                            ]
                                        "
                                        :disabled="disabled"
                                        @update:model-value="
                                            set(
                                                entry.block.id,
                                                value.key,
                                                $event,
                                            )
                                        "
                                    />
                                </WritingHelpInBlock>
                            </div>
                        </div>

                        <div
                            v-if="entry.index < blocks.length - 1 && !full"
                            class="flex justify-center"
                            :class="disabled && 'invisible'"
                        >
                            <button
                                type="button"
                                class="-mb-2 flex h-11 w-16 items-center justify-center rounded-sm text-muted-foreground hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none sm:h-6"
                                :aria-label="`Add a block after ${nameOf(entry.block, entry.index)}`"
                                @click="adding = entry.index + 1"
                            >
                                <Plus class="size-4" />
                            </button>
                        </div>
                    </li>
                </template>
            </ul>

            <p
                v-if="blocks.length === 0 && undoable === null"
                class="text-sm text-muted-foreground"
            >
                This page has no blocks yet.
            </p>

            <div
                class="flex flex-wrap items-center gap-3"
                :class="disabled && 'invisible'"
            >
                <Button
                    :id="`field-${field.uuid}`"
                    type="button"
                    variant="outline"
                    class="h-11 sm:h-9"
                    :disabled="full || offered.length === 0"
                    @click="adding = blocks.length"
                >
                    <Plus />
                    Add a block
                </Button>
                <SuggestBlocks
                    v-if="suggestFor !== undefined && !disabled"
                    :model="suggestFor"
                    :field="field.uuid"
                    :types="types"
                    :button="blocks.length === 0"
                    @add="fill"
                    @close-auto-focus="closed"
                />
                <p v-if="full" class="text-sm text-muted-foreground">
                    {{
                        blocks.length > most
                            ? `This page can hold ${most} blocks and has ${blocks.length}, so none can be added.`
                            : `This page has ${blocks.length} blocks, which is the most it can hold.`
                    }}
                </p>
            </div>
        </div>

        <Dialog
            :open="adding !== null"
            @update:open="(open) => !open && (adding = null)"
        >
            <DialogContent
                class="max-h-[90vh] overflow-y-auto sm:max-w-lg"
                @close-auto-focus="closed"
            >
                <DialogHeader>
                    <DialogTitle>Add a block</DialogTitle>
                    <DialogDescription>
                        Pick what goes on the page.
                    </DialogDescription>
                </DialogHeader>
                <div class="grid gap-2">
                    <button
                        v-for="type in offered"
                        :key="type.key"
                        type="button"
                        class="flex items-start gap-3 rounded-md border p-3 text-left hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                        @click="add(type)"
                    >
                        <FieldTypeIcon
                            :name="type.icon"
                            class="mt-0.5 size-5 shrink-0 text-muted-foreground"
                        />
                        <span class="grid gap-0.5">
                            <span class="text-sm font-medium">{{
                                type.label
                            }}</span>
                            <span class="text-sm text-muted-foreground">{{
                                type.description
                            }}</span>
                        </span>
                    </button>
                </div>
            </DialogContent>
        </Dialog>
    </FieldShell>
</template>
