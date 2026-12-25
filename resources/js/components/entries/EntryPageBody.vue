<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import HookSlot from '@/components/HookSlot.vue';

/**
 * The page of an entry's form, with what modules show beside it in a column
 * of its own. A save can add the first part or take the last one away, so the
 * form stays in the same element either way. Another one would draw it again
 * and lose the open tab.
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
            'lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start'
        "
    >
        <div class="flex min-w-0 flex-col gap-4">
            <slot />
        </div>
        <aside v-if="beside" class="flex min-w-0 flex-col gap-4">
            <HookSlot name="entry_form" />
        </aside>
    </div>
</template>
