<script setup lang="ts">
import { EMPTY_CELL } from '@/fields/display';
import type { BlockChange, FieldChange } from '@/lib/entryDiff';

/**
 * What changed in one field. Text shows removed and added words in place,
 * a list shows the items that left and came, and anything else its value
 * before and after. Blocks show one at a time, and each value inside one is
 * shown by this same component. The default slot sits beside the field's name.
 */
defineProps<{ change: FieldChange }>();

/** Whether there is more to say about a block than that it moved. */
const hasContents = (
    block: BlockChange,
): block is BlockChange & { kind: 'changed' } =>
    block.kind === 'changed' &&
    (block.values.length > 0 || block.contentsChanged);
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

        <ul v-else-if="change.kind === 'blocks'" class="grid gap-2 text-sm">
            <li
                v-for="block in change.blocks"
                :key="`${block.kind}-${block.id}`"
                class="grid gap-2"
            >
                <p v-if="block.kind === 'added'" class="break-words">
                    {{ block.label }} was added<template v-if="block.words"
                        >:
                        <ins
                            class="rounded-xs bg-success/15 text-success no-underline"
                            ><span class="sr-only">Added: </span>“{{
                                block.words
                            }}”</ins
                        ></template
                    ><template v-else>.</template>
                    <template v-if="block.hidden">{{
                        ' It is hidden.'
                    }}</template>
                </p>
                <p v-else-if="block.kind === 'removed'" class="break-words">
                    {{ block.label }} was removed<template v-if="block.words"
                        >:
                        <del
                            class="rounded-xs bg-destructive/10 text-destructive"
                            ><span class="sr-only">Removed: </span>“{{
                                block.words
                            }}”</del
                        ></template
                    ><template v-else>.</template>
                </p>
                <p v-else-if="block.kind === 'changed' && block.to !== null">
                    <!-- Others can move around a block that keeps its number. -->
                    {{ block.label }} moved<template
                        v-if="block.from !== block.to"
                    >
                        from {{ block.from }} to {{ block.to }}</template
                    >.
                </p>
                <p v-if="block.kind === 'changed' && block.visibility">
                    {{ block.label }}
                    {{
                        block.visibility === 'hidden'
                            ? 'was hidden.'
                            : 'is shown again.'
                    }}
                </p>

                <div v-if="hasContents(block)" class="grid gap-2 border-l pl-3">
                    <p class="font-medium">{{ block.label }}</p>
                    <p
                        v-if="block.contentsChanged"
                        class="text-muted-foreground"
                    >
                        Its contents changed.
                    </p>
                    <FieldChangeView
                        v-for="value in block.values"
                        :key="value.field.uuid"
                        :change="value"
                    />
                </div>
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
