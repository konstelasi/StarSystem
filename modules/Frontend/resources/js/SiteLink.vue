<script setup lang="ts">
import { Button } from '@starsystem/ui';
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { keepChoice, readChoice } from './beside';
import type { Choice, Width } from './beside';
import PageBeside from './PageBeside.vue';

/** Beside the form of a saved entry whose model has an address on the site. */
defineProps<{
    url: string | null;
    preview_url: string;
    /** The saved page without the preview's bar, to show beside the form. */
    beside_url: string;
    /** Changes with each save, which is when the page is loaded again. */
    version: number;
}>();

// Beside the form only where both have room. A narrower screen has Preview.
const screen = window.matchMedia('(min-width: 1280px)');
const wide = ref(screen.matches);
const resized = () => (wide.value = screen.matches);
screen.addEventListener('change', resized);
onBeforeUnmount(() => screen.removeEventListener('change', resized));

const choice = ref<Choice>(readChoice());
const shown = computed(() => wide.value && choice.value.open);

async function choose(changes: Partial<Choice>, focus?: string) {
    choice.value = { ...choice.value, ...changes };
    keepChoice(choice.value);

    // The button that was pressed goes away with the change.
    if (focus !== undefined) {
        await nextTick();
        document.querySelector<HTMLElement>(focus)?.focus();
    }
}

const open = () =>
    choose({ open: true }, `[data-width="${choice.value.width}"]`);
const hide = () => choose({ open: false }, '[data-show-beside]');
const setWidth = (width: Width) => choose({ width });
</script>

<template>
    <div style="display: grid; gap: 0.5rem">
        <Button v-if="url" variant="outline" as-child>
            <a :href="url" target="_blank" rel="noopener">View on your site</a>
        </Button>
        <Button variant="outline" as-child>
            <a :href="preview_url" target="_blank" rel="noopener">Preview</a>
        </Button>
        <Button
            v-if="wide && !choice.open"
            type="button"
            variant="outline"
            data-show-beside
            @click="open"
        >
            Show the page beside the form
        </Button>
        <p
            v-if="!shown"
            style="font-size: 0.875rem; color: var(--muted-foreground)"
        >
            Shows what is saved. Save first to see your latest changes.
        </p>
    </div>
    <PageBeside
        v-if="shown"
        :url="beside_url"
        :version="version"
        :width="choice.width"
        @width="setWidth"
        @hide="hide"
    />
</template>
