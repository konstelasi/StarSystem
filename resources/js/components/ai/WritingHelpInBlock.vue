<script setup lang="ts">
import { provideWritingHelpInBlock } from '@/components/ai/writingHelpContext';

/** Tells the writing help in the inputs inside it which block they are in. */
const props = defineProps<{ field: string; block: string }>();

provideWritingHelpInBlock(props.field, props.block);
</script>

<template>
    <slot />
</template>
