<script setup lang="ts">
import { EMPTY_CELL } from '@/fields/display';
import type { FieldChange } from '@/lib/entryDiff';

/**
 * What changed in one field. Text shows removed and added words in place,
 * a list shows the items that left and came, and anything else its value
 * before and after. The default slot sits beside the field's name.
 */
defineProps<{ change: FieldChange }>();
</script>

<template>
    <section class="grid gap-1.5">
        <h4 class="flex flex-wrap items-center gap-x-2 text-sm font-medium">
            {{ change.field.label }}
            <slot />
        </h4>

        <p
            v-if="change.kind === 'text' && change.formattingOnly"
            class="text-sm text-muted-foreground"
        >
            Only the formatting changed.
        </p>
        <!-- One line, because the text keeps its own line breaks. -->
        <!-- prettier-ignore -->
        <p
            v-else-if="change.kind === 'text'"
            class="text-sm break-words whitespace-pre-wrap"
            :class="{ 'font-mono text-xs': change.field.type === 'code' }"
        ><template v-for="(part, index) in change.parts" :key="index"><del v-if="part.kind === 'removed'" class="rounded-xs bg-destructive/10 text-destructive"><span class="sr-only">Removed: </span>{{ part.text }}</del><ins v-else-if="part.kind === 'added'" class="rounded-xs bg-success/15 text-success no-underline"><span class="sr-only">Added: </span>{{ part.text }}</ins><template v-else>{{ part.text }}</template></template></p>

        <ul v-else-if="change.kind === 'list'" class="grid gap-0.5 text-sm">
            <li
                v-for="(item, index) in change.removed"
                :key="`removed-${index}`"
            >
                <del class="text-destructive"
                    ><span class="sr-only">Removed: </span>{{ item }}</del
                >
            </li>
            <li v-for="(item, index) in change.added" :key="`added-${index}`">
                <ins class="text-success no-underline"
                    ><span class="sr-only">Added: </span>{{ item }}</ins
                >
            </li>
            <li
                v-if="change.removed.length + change.added.length === 0"
                class="text-muted-foreground"
            >
                Only the order changed.
            </li>
        </ul>

        <p v-else class="text-sm break-words">
            <del class="text-destructive"
                ><span class="sr-only">Before: </span
                >{{ change.before || EMPTY_CELL }}</del
            >
            <span class="mx-2 text-muted-foreground" aria-hidden="true">→</span>
            <ins class="text-success no-underline"
                ><span class="sr-only">After: </span
                >{{ change.after || EMPTY_CELL }}</ins
            >
        </p>
    </section>
</template>
