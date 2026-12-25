<script setup lang="ts">
import { Head, setLayoutProps } from '@inertiajs/vue3';
import { computed, onErrorCaptured, shallowRef, watch } from 'vue';
import type { Component } from 'vue';
import { toast } from 'vue-sonner';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Spinner } from '@/components/ui/spinner';
import { ACTION_FAILED, fromAnAction } from '@/lib/moduleErrors';
import { installModuleKit } from '@/lib/moduleKit';

const props = defineProps<{
    module: { slug: string; name: string };
    page: { key: string; title: string };
    /** The module's script, or null when there is a problem. */
    src: string | null;
    stylesheet: string | null;
    component: string;
    /** PHP sends an empty array as [] rather than {}. */
    props: Record<string, unknown> | unknown[];
    problem: string | null;
}>();

setLayoutProps({
    breadcrumbs: [
        {
            title: props.page.title,
            href: `/admin/pages/${props.module.slug}/${props.page.key}`,
        },
    ],
});

const loaded = shallowRef<Component | null>(null);
const failed = shallowRef(false);
const bound = computed(() => (Array.isArray(props.props) ? {} : props.props));

async function load(src: string, name: string): Promise<void> {
    try {
        // The script reads window.StarSystem as it first runs.
        installModuleKit();

        const script = (await import(/* @vite-ignore */ src)) as Record<
            string,
            Component | undefined
        >;
        const component = script[name];

        if (!component) {
            throw new Error(`${src} has no export named ${name}.`);
        }

        loaded.value = component;
    } catch (error) {
        console.error(error);
        failed.value = true;
    }
}

watch(
    () => [props.src, props.component] as const,
    ([src, name]) => {
        loaded.value = null;
        failed.value = false;

        if (src !== null) {
            void load(src, name);
        }
    },
    { immediate: true },
);

// A module's page that throws while drawing leaves the admin around it working.
// After a failed press the page stays, with what was typed in it.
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
    <Head :title="page.title">
        <link
            v-if="stylesheet"
            head-key="module-style"
            rel="stylesheet"
            :href="stylesheet"
        />
    </Head>

    <PageBody v-if="problem || failed">
        <PageHeader :title="page.title" />
        <Alert variant="destructive">
            <AlertDescription>
                {{
                    problem ??
                    `This page could not be loaded. It comes from the ${module.name} module.`
                }}
            </AlertDescription>
        </Alert>
    </PageBody>

    <component :is="loaded" v-else-if="loaded" v-bind="bound" />

    <PageBody v-else>
        <Spinner />
    </PageBody>
</template>
