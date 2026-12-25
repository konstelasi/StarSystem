<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import SlotPart from '@/components/SlotPart.vue';
import { moduleComponent } from '@/lib/moduleComponent';

/**
 * Draws what modules added to one place on a page, from the page's
 * `hookSlots` prop.
 */
const props = defineProps<{
    name: 'dashboard' | 'entry_list' | 'entry_form';
}>();

type Item = {
    component: string;
    props: Record<string, unknown> | unknown[];
    src: string;
};

const page = usePage();

const parts = computed(() => {
    const slots = page.props.hookSlots as Record<string, Item[]> | undefined;

    return (slots?.[props.name] ?? []).map((item, index) => ({
        key: `${index}:${item.component}:${item.src}`,
        component: moduleComponent(
            item.src,
            item.component.split('::')[1],
            true,
        ),
        // PHP sends an empty props array as [] rather than {}.
        bound: Array.isArray(item.props) ? {} : item.props,
    }));
});
</script>

<template>
    <SlotPart v-for="part in parts" :key="part.key">
        <component :is="part.component" v-bind="part.bound" />
    </SlotPart>
</template>
