<script setup lang="ts">
import { Button } from '@starsystem/ui';

/** Beside the form of a saved entry whose model has an address on the site. */
defineProps<{ url: string | null; preview_url: string }>();
</script>

<template>
    <div style="display: grid; gap: 0.5rem">
        <Button v-if="url" variant="outline" as-child>
            <a :href="url" target="_blank" rel="noopener">View on your site</a>
        </Button>
        <Button variant="outline" as-child>
            <a :href="preview_url" target="_blank" rel="noopener">Preview</a>
        </Button>
        <p style="font-size: 0.875rem; color: var(--muted-foreground)">
            Shows what is saved. Save first to see your latest changes.
        </p>
    </div>
</template>
