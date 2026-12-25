<script setup lang="ts">
/** On the dashboard, while there are messages from visitors nobody has read. */
defineProps<{
    count: number;
    url: string;
}>();

// A module's page has its own stylesheet only, so this part brings its styles.
const line = {
    display: 'flex',
    flexWrap: 'wrap' as const,
    alignItems: 'baseline',
    gap: '0.75rem',
    maxWidth: '48rem',
    border: '1px solid var(--border)',
    borderRadius: 'var(--radius)',
    padding: '1rem',
    fontSize: '0.875rem',
};
const link = { textDecoration: 'underline' };
</script>

<template>
    <p :style="line" data-test="unread-messages">
        <strong
            >{{ count }} new {{ count === 1 ? 'message' : 'messages' }}</strong
        >
        <a :href="url" :style="link">Read them</a>
    </p>
</template>
