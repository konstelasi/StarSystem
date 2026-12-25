<script setup lang="ts">
/** On the dashboard, while visitors find no home page. */
defineProps<{
    /** The address the Website page names, or empty when it names none. */
    address: string;
    /** Whether the pages at the root address are of a private model. */
    private: boolean;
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
    <div :style="box" role="status" data-test="home-missing">
        <strong>Visitors find no home page.</strong>
        <p>
            <template v-if="$props.private">
                The pages at the root address are private, so visitors see none
                of them. Make their model public under Public access.
            </template>
            <template v-else-if="address">
                No published page has the address <code>{{ address }}</code
                >, which the Website page names as the home page.
            </template>
            <template v-else>
                The Website page doesn't say which page it is.
            </template>
            <a v-if="url" :href="url" :style="link">Open the Website page</a>
        </p>
    </div>
</template>
