<script setup lang="ts">
import { ArrowDown, ArrowUp, FileIcon, FolderOpen, X } from '@lucide/vue';
import { computed, nextTick, onMounted, reactive, useTemplateRef } from 'vue';
import { useEntryFormContext } from '@/components/entries/entryFormContext';
import FilePicker from '@/components/files/FilePicker.vue';
import FileThumb from '@/components/files/FileThumb.vue';
import { Button } from '@/components/ui/button';
import FieldShell from '@/fields/parts/FieldShell.vue';
import {
    asStringList,
    booleanSetting,
    stringListSetting,
} from '@/fields/support';
import type { FieldRendererProps } from '@/fields/support';
import { listFiles } from '@/lib/files';
import type { FileKind, StoredFile } from '@/types/files';

/**
 * Stores file uuids: a list when `multiple` is on, otherwise one uuid or
 * null. `accept` (extensions or MIME types) is shown as a hint. <FilePicker>
 * only filters by a coarser kind, so it is told about `accept` when nothing
 * but pictures fit. The server checks the picked files either way.
 */
const props = defineProps<FieldRendererProps>();
const emit = defineEmits<{
    'update:modelValue': [value: string[] | string | null];
}>();

const multiple = computed(() => booleanSetting(props.field, 'multiple'));
const accept = computed(() => stringListSetting(props.field, 'accept'));
const files = computed(() => asStringList(props.modelValue));

const pictures = computed(
    () =>
        accept.value.length > 0 &&
        accept.value.every((item) => item.startsWith('image/')),
);
// Computed, so the picker isn't handed a new list on each render.
const kinds = computed<FileKind[] | undefined>(() =>
    pictures.value ? ['image'] : undefined,
);
const choose = computed(() => {
    if (pictures.value) {
        return multiple.value ? 'Choose pictures' : 'Choose a picture';
    }

    return multiple.value ? 'Choose files' : 'Choose a file';
});

// The model builder's preview has no form around it.
const context = useEntryFormContext();
const chosen = context?.picked ?? reactive(new Map<string, StoredFile>());

const chips = computed(() =>
    files.value.map((uuid) => {
        const file = chosen.get(uuid);

        return {
            uuid,
            file,
            // A file in the trash has no name to give.
            name:
                file?.name ??
                context?.files.value[uuid.toLowerCase()] ??
                "A file that isn't available",
        };
    }),
);

// A file chosen before this visit is only a name until its details are here.
onMounted(async () => {
    const missing = files.value.filter((uuid) => !chosen.has(uuid));

    if (missing.length === 0) {
        return;
    }

    try {
        const { data } = await listFiles({
            uuids: missing.slice(0, 100),
            perPage: 100,
        });

        for (const file of data) {
            const held = missing.find(
                (uuid) => uuid.toLowerCase() === file.uuid.toLowerCase(),
            );

            if (held !== undefined) {
                chosen.set(held, file);
            }
        }
    } catch {
        // Someone without the media library is refused, and the names are
        // still right.
    }
});

const list = useTemplateRef<HTMLElement>('list');

async function move(index: number, by: -1 | 1) {
    const to = index + by;

    if (to < 0 || to >= files.value.length) {
        return;
    }

    const next = [...files.value];
    [next[index], next[to]] = [next[to], next[index]];
    emit('update:modelValue', next);

    // The row is moved in the page, which takes the focus off its button.
    await nextTick();
    list.value?.children[to]
        ?.querySelector<HTMLElement>(`[data-move="${by}"]`)
        ?.focus();
}

const remove = (id: string) => {
    const rest = files.value.filter((item) => item !== id);

    emit('update:modelValue', multiple.value ? rest : null);
};

const picked = (uuids: string[], found: StoredFile[]) => {
    for (const file of found) {
        chosen.set(file.uuid, file);
    }

    emit('update:modelValue', multiple.value ? uuids : (uuids[0] ?? null));
};

/** 44 pixels for a finger on a phone, smaller beside a mouse. */
const TOUCH = 'h-11 w-11 shrink-0 sm:size-7';
</script>

<template>
    <FieldShell
        v-slot="{ id, describedBy, invalid }"
        :field="field"
        :error="error"
    >
        <div
            class="rounded-md border border-dashed p-4"
            :class="{ 'border-destructive': invalid }"
        >
            <ul v-if="files.length > 0" ref="list" class="mb-3 grid gap-2">
                <li
                    v-for="(chip, index) in chips"
                    :key="chip.uuid"
                    class="flex items-center gap-2 rounded-md bg-muted/60 px-2 py-1.5 text-sm"
                >
                    <FileThumb
                        v-if="chip.file"
                        :file="chip.file"
                        class="size-8 shrink-0 rounded [&_span]:hidden [&_svg]:size-4"
                    />
                    <FileIcon
                        v-else
                        class="size-4 shrink-0 text-muted-foreground"
                    />
                    <span class="min-w-0 flex-1 truncate" :title="chip.name">{{
                        chip.name
                    }}</span>
                    <template v-if="multiple && !disabled && files.length > 1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            data-move="-1"
                            :class="[TOUCH, index === 0 && 'opacity-40']"
                            :aria-label="`Move ${chip.name} earlier`"
                            :aria-disabled="index === 0 || undefined"
                            @click="move(index, -1)"
                        >
                            <ArrowUp />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            data-move="1"
                            :class="[
                                TOUCH,
                                index === files.length - 1 && 'opacity-40',
                            ]"
                            :aria-label="`Move ${chip.name} later`"
                            :aria-disabled="
                                index === files.length - 1 || undefined
                            "
                            @click="move(index, 1)"
                        >
                            <ArrowDown />
                        </Button>
                    </template>
                    <Button
                        v-if="!disabled"
                        type="button"
                        variant="ghost"
                        size="icon"
                        :class="TOUCH"
                        :aria-label="`Remove ${chip.name}`"
                        @click="remove(chip.uuid)"
                    >
                        <X />
                    </Button>
                </li>
            </ul>

            <div class="flex flex-wrap items-center gap-3">
                <FilePicker
                    :accept="kinds"
                    :title="choose"
                    :multiple="multiple"
                    :selected="files"
                    @select="picked"
                >
                    <template #trigger>
                        <Button
                            :id="id"
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="disabled"
                            :aria-describedby="describedBy"
                        >
                            <FolderOpen />
                            {{ choose }}
                        </Button>
                    </template>
                </FilePicker>
                <span
                    v-if="accept.length > 0 && !pictures"
                    class="text-xs text-muted-foreground"
                >
                    Allowed: {{ accept.join(', ') }}
                </span>
            </div>
        </div>
    </FieldShell>
</template>
