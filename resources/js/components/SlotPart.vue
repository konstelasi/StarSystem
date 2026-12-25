<script setup lang="ts">
import { onErrorCaptured, ref } from 'vue';

/** Keeps a module's part that throws from taking the page down with it. */
const failed = ref(false);

onErrorCaptured(() => {
    failed.value = true;

    return false;
});
</script>

<template>
    <slot v-if="!failed" />
</template>
