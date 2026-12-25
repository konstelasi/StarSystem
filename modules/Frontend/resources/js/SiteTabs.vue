<script setup lang="ts">
import { nextTick, ref } from 'vue';
import { TAB_TITLES, TABS, tabAfterKey } from './siteTabs';
import type { TabName } from './siteTabs';

defineProps<{
    /** The tabs that hold a refused field. */
    refused: TabName[];
}>();

/** The open tab. Each tab controls the panel "site-panel-<name>". */
const open = defineModel<TabName>({ required: true });

const row = ref<HTMLElement | null>(null);

/** Arrow keys open the tab they move to, as the tabs cost nothing to show. */
async function move(event: KeyboardEvent) {
    const next = tabAfterKey(open.value, event.key);

    if (next === null) {
        return;
    }

    event.preventDefault();
    open.value = next;
    await nextTick();
    row.value?.querySelector<HTMLElement>(`#site-tab-${next}`)?.focus();
}
</script>

<template>
    <div
        ref="row"
        class="frontend-tabs"
        role="tablist"
        aria-label="Parts of the page"
        @keydown="move"
    >
        <button
            v-for="tab in TABS"
            :id="`site-tab-${tab}`"
            :key="tab"
            type="button"
            role="tab"
            class="frontend-tab"
            :aria-selected="open === tab"
            :aria-controls="`site-panel-${tab}`"
            :tabindex="open === tab ? 0 : -1"
            @click="open = tab"
        >
            {{ TAB_TITLES[tab] }}
            <span v-if="refused.includes(tab)" class="frontend-attention"
                >needs attention</span
            >
        </button>
    </div>
</template>
