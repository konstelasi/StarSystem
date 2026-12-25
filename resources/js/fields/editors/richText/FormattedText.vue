<script setup lang="ts">
import { computed } from 'vue';
import { checkHtml } from '@/fields/editors/richText/html';

/**
 * Rich text to read, not to edit. What reaches the page is what the editor
 * wrote itself, so it holds no script, whatever the text held.
 */
const props = defineProps<{ html: string }>();

const text = computed(() => checkHtml(props.html));
</script>

<template>
    <div>
        <!-- eslint-disable-next-line vue/no-v-html -->
        <div class="rich-text" v-html="text.output" />
        <p v-if="!text.same" class="mt-2 text-xs text-muted-foreground">
            Not shown here are {{ text.lost.join(', ') }}.
        </p>
    </div>
</template>
