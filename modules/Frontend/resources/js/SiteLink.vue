<script setup lang="ts">
import { Button } from '@starsystem/ui';

/** Beside the form of an entry that has a page on the site. */
defineProps<{ url: string }>();
</script>

<template>
    <Button variant="outline" as-child>
        <a :href="url" target="_blank" rel="noopener">View on your site</a>
    </Button>
</template>
