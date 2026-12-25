<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import HookSlot from '@/components/HookSlot.vue';

/**
 * The page of an entry's form, with what modules show beside it in a column
 * of its own. A save can add the first part or take the last one away, so the
 * form stays in the same element either way. Another one would draw it again
 * and lose the open tab. A part asks for a wider column by setting
 * --entry-beside on the document, and the column is as tall as the form, so
 * that something in it can stay in view.
 */
const page = usePage();

const beside = computed(() => {
    const slots = page.props.hookSlots as Record<string, unknown[]> | undefined;

    return (slots?.entry_form?.length ?? 0) > 0;
});
</script>

<template>
    <div
        class="flex flex-1 flex-col gap-6 p-4"
        :class="
            beside &&
            'lg:grid lg:grid-cols-[minmax(0,1fr)_var(--entry-beside,20rem)] lg:items-start'
        "
    >
        <div class="flex min-w-0 flex-col gap-4">
            <slot />
        </div>
        <aside
            v-if="beside"
            class="flex min-w-0 flex-col gap-4 lg:self-stretch"
        >
            <HookSlot name="entry_form" />
        </aside>
    </div>
</template>
