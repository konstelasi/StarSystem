<script setup lang="ts">
import { Check } from '@lucide/vue';
import FileThumb from '@/components/files/FileThumb.vue';
import { formatSize } from '@/lib/files';
import { cn } from '@/lib/utils';
import type { StoredFile } from '@/types/files';

/**
 * Files as a grid of tiles or a list, shared by the media library and the
 * file picker. Clicking selects; double-click or Enter opens.
 */
defineProps<{
    files: StoredFile[];
    view: 'grid' | 'list';
    selected: string[];
    compact?: boolean;
}>();

const emit = defineEmits<{
    select: [file: StoredFile, event: MouseEvent | KeyboardEvent];
    open: [file: StoredFile];
}>();

const lacksAlt = (file: StoredFile) => file.kind === 'image' && !file.alt;

const formatDate = (iso: string) => new Date(iso).toLocaleDateString();
</script>

<template>
    <div
        v-if="view === 'grid'"
        :class="
            cn(
                'grid gap-3',
                compact
                    ? 'grid-cols-[repeat(auto-fill,minmax(7.5rem,1fr))]'
                    : 'grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))]',
            )
        "
        role="listbox"
        aria-label="Files"
        aria-multiselectable="true"
    >
        <button
            v-for="file in files"
            :key="file.uuid"
            type="button"
            role="option"
            :aria-selected="selected.includes(file.uuid)"
            :title="file.name"
            :class="
                cn(
                    'group relative flex flex-col overflow-hidden rounded-lg border text-left transition outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                    selected.includes(file.uuid)
                        ? 'border-primary ring-2 ring-primary'
                        : 'hover:border-foreground/30',
                )
            "
            @click="emit('select', file, $event)"
            @dblclick="emit('open', file)"
            @keydown.enter.prevent="emit('open', file)"
        >
            <FileThumb :file="file" class="aspect-square w-full" />
            <span class="truncate px-2 py-1.5 text-xs">{{ file.name }}</span>
            <span
                v-if="lacksAlt(file)"
                class="absolute top-1.5 left-1.5 rounded bg-background/90 px-1.5 py-0.5 text-[10px] font-medium"
            >
                No alt text
            </span>
            <span
                v-if="selected.includes(file.uuid)"
                class="absolute top-1.5 right-1.5 flex size-5 items-center justify-center rounded-full bg-primary text-primary-foreground"
            >
                <Check class="size-3.5" />
            </span>
        </button>
    </div>

    <div v-else class="data-table rounded-lg border">
        <table class="w-full text-sm">
            <thead>
                <tr>
                    <th class="py-2 pr-4 pl-3">Name</th>
                    <th class="py-2 pr-4">Size</th>
                    <th v-if="!compact" class="py-2 pr-4 max-sm:hidden">
                        Type
                    </th>
                    <th v-if="!compact" class="py-2 pr-3 max-sm:hidden">
                        Uploaded
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="file in files"
                    :key="file.uuid"
                    :class="
                        cn(
                            'cursor-pointer focus-within:bg-accent',
                            selected.includes(file.uuid)
                                ? 'bg-accent'
                                : 'hover:bg-accent/50',
                        )
                    "
                    @click="emit('select', file, $event)"
                    @dblclick="emit('open', file)"
                >
                    <!-- Takes what the other columns leave, so a long name is
                         cut short and does not push them off the screen. -->
                    <td class="w-full max-w-0 py-1.5 pr-4 pl-3">
                        <div class="flex min-w-0 items-center gap-3">
                            <FileThumb
                                :file="file"
                                class="size-8 shrink-0 rounded [&_span]:hidden [&_svg]:size-4"
                            />
                            <button
                                type="button"
                                class="min-w-0 truncate rounded text-left outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                :title="file.name"
                                :aria-pressed="selected.includes(file.uuid)"
                                @keydown.enter.prevent="emit('open', file)"
                            >
                                {{ file.name }}
                            </button>
                            <span
                                v-if="lacksAlt(file)"
                                class="shrink-0 rounded border px-1.5 text-[10px] text-muted-foreground"
                            >
                                No alt text
                            </span>
                        </div>
                    </td>
                    <td class="py-1.5 pr-4 whitespace-nowrap tabular-nums">
                        {{ formatSize(file.size) }}
                    </td>
                    <td
                        v-if="!compact"
                        class="py-1.5 pr-4 whitespace-nowrap text-muted-foreground max-sm:hidden"
                    >
                        {{ file.extension.toUpperCase() }}
                    </td>
                    <td
                        v-if="!compact"
                        class="py-1.5 pr-3 whitespace-nowrap text-muted-foreground max-sm:hidden"
                    >
                        {{ formatDate(file.createdAt) }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
