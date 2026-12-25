<script setup lang="ts">
import { toRef } from 'vue';
import { useLeaveGuard } from '@/composables/useLeaveGuard';

const props = defineProps<{
    /** Whether the page holds something that isn't saved yet. */
    dirty: boolean;
}>();

useLeaveGuard(toRef(props, 'dirty'));
</script>

<!-- Draws nothing. While it is dirty, leaving the page asks first. -->
<template><!-- --></template>
