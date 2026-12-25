<script setup lang="ts">
import { onErrorCaptured, ref } from 'vue';
import { toast } from 'vue-sonner';
import { ACTION_FAILED, fromAnAction } from '@/lib/moduleErrors';

/** Keeps a module's part that throws from taking the page down with it. */
const failed = ref(false);

onErrorCaptured((error, _instance, info) => {
    console.error(error);

    if (fromAnAction(info)) {
        toast.error(ACTION_FAILED, { id: 'module-action' });
    } else {
        failed.value = true;
    }

    return false;
});
</script>

<template>
    <slot v-if="!failed" />
</template>
