<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import PageBody from '@/components/PageBody.vue';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';

const props = defineProps<{
    title: string;
    /** Made on the server from a file that ships with StarSystem. */
    html: string;
}>();

setLayoutProps({ breadcrumbs: [{ title: props.title, href: '#' }] });

// A guide opened in a new tab has nowhere to go back to.
const canGoBack = ref(false);

onMounted(() => {
    canGoBack.value = window.history.length > 1;
});

const goBack = () => window.history.back();

// Links between guides stay in the app, without loading the page again.
function follow(event: MouseEvent) {
    const link = (event.target as HTMLElement).closest('a');
    const href = link?.getAttribute('href');

    if (
        href?.startsWith('/') &&
        event.button === 0 &&
        !(event.ctrlKey || event.metaKey || event.shiftKey)
    ) {
        event.preventDefault();
        router.visit(href);
    }
}
</script>

<template>
    <Head :title="title" />

    <PageBody>
        <div>
            <Button v-if="canGoBack" variant="ghost" size="sm" @click="goBack">
                <ArrowLeft />
                Back
            </Button>
            <Button v-else variant="ghost" size="sm" as-child>
                <Link :href="dashboard()">
                    <ArrowLeft />
                    Back
                </Link>
            </Button>
        </div>

        <article class="guide max-w-3xl" v-html="html" @click="follow" />
    </PageBody>
</template>

<style scoped>
.guide {
    line-height: 1.7;
    overflow-wrap: break-word;
}
.guide :deep(h1),
.guide :deep(h2),
.guide :deep(h3) {
    font-weight: 600;
    line-height: 1.3;
    margin: 1.75em 0 0.5em;
}
.guide :deep(h1) {
    font-size: 1.5rem;
    margin-top: 0;
}
.guide :deep(h2) {
    font-size: 1.2rem;
}
.guide :deep(p),
.guide :deep(ul),
.guide :deep(ol),
.guide :deep(pre),
.guide :deep(table) {
    margin: 0 0 1em;
}
.guide :deep(ul) {
    list-style: disc;
    padding-left: 1.5rem;
}
.guide :deep(ol) {
    list-style: decimal;
    padding-left: 1.5rem;
}
.guide :deep(a) {
    text-decoration: underline;
    text-underline-offset: 4px;
}
.guide :deep(code) {
    background: var(--muted);
    border-radius: 0.25rem;
    font-size: 0.85em;
    padding: 0.1em 0.3em;
}
.guide :deep(pre) {
    background: var(--muted);
    border-radius: 0.5rem;
    overflow-x: auto;
    padding: 0.9rem 1rem;
}
.guide :deep(pre code) {
    background: none;
    padding: 0;
}
.guide :deep(table) {
    border-collapse: collapse;
    display: block;
    overflow-x: auto;
}
.guide :deep(th),
.guide :deep(td) {
    border: 1px solid var(--border);
    padding: 0.35rem 0.7rem;
    text-align: left;
    vertical-align: top;
}
</style>
