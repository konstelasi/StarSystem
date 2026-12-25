<script setup lang="ts">
/** On the dashboard, while the contact form's page can't be found by visitors. */
defineProps<{
    page: string;
    /** Null when the account can't open the Website page. */
    url: string | null;
}>();

// A module's page has its own stylesheet only, so this part brings its styles.
const box = {
    display: 'grid',
    gap: '0.25rem',
    maxWidth: '48rem',
    border: '1px solid var(--border)',
    borderRadius: 'var(--radius)',
    padding: '1rem',
    fontSize: '0.875rem',
};
const link = { textDecoration: 'underline' };
</script>

<template>
    <div :style="box" role="status" data-test="hidden-contact-form">
        <strong>Visitors can't send you messages.</strong>
        <p>
            The contact form isn't shown, because no published page has the
            address <code>{{ page }}</code
            >.
            <a v-if="url" :href="url" :style="link">Open the Website page</a>
        </p>
    </div>
</template>
