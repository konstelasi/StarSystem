<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import HookSlot from '@/components/HookSlot.vue';
import PageBody from '@/components/PageBody.vue';

/**
 * The page of an entry's form, with what modules show beside it in a column
 * of its own. Without any, it is a plain page body.
 */
const page = usePage();

const beside = computed(() => {
    const slots = page.props.hookSlots as Record<string, unknown[]> | undefined;

    return (slots?.entry_form?.length ?? 0) > 0;
});
</script>

<template>
    <PageBody v-if="!beside">
        <slot />
    </PageBody>
    <div
        v-else
        class="flex flex-1 flex-col gap-6 p-4 lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start"
    >
        <div class="flex min-w-0 flex-col gap-4">
            <slot />
        </div>
        <aside class="flex min-w-0 flex-col gap-4">
            <HookSlot name="entry_form" />
        </aside>
    </div>
</template>
