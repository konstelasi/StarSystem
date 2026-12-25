<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, pick, show, store } from '@/routes/admin/import';

const props = defineProps<{
    imports: {
        id: number;
        fileName: string;
        status: string;
        startedAt: string | null;
    }[];
    placed: { name: string; size: number }[];
    folder: string;
    maxUpload: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Import', href: index() }],
    },
});

const upload = useForm<{ file: File | null }>({ file: null });
const chosen = useForm({ name: '' });

const error = computed(
    () => upload.errors.file ?? (chosen.errors as { file?: string }).file,
);

const choose = (event: Event) => {
    upload.file = (event.target as HTMLInputElement).files?.[0] ?? null;
};

const use = (name: string) => {
    chosen.name = name;
    chosen.post(pick.url());
};

const words: Record<string, string> = {
    scanning: 'Reading the file',
    ready: 'Waiting for your choices',
    importing: 'Importing',
    done: 'Finished',
    undoing: 'Undoing',
    undone: 'Undone',
    failed: 'Could not be read',
};

const megabytes = (bytes: number) => (bytes / 1048576).toFixed(1);
const formatTime = (iso: string) => new Date(iso).toLocaleString();
</script>

<template>
    <Head title="Import" />

    <PageBody>
        <PageHeader
            title="Import from WordPress"
            description="Bring posts, pages and media from an existing WordPress site."
        />

        <section class="max-w-2xl space-y-3">
            <p class="text-sm">
                In WordPress, open Tools, then Export, choose All content and
                download the file. Give that file to StarSystem here.
            </p>

            <form
                class="flex flex-wrap items-center gap-2"
                @submit.prevent="upload.post(store.url())"
            >
                <Input
                    type="file"
                    accept=".xml"
                    class="max-w-sm"
                    aria-label="WordPress export file"
                    @change="choose"
                />
                <Button
                    type="submit"
                    :disabled="!upload.file || upload.processing"
                >
                    <Spinner v-if="upload.processing" />
                    Upload
                </Button>
            </form>
            <InputError :message="error" />

            <p class="text-sm text-muted-foreground">
                This server takes uploads up to {{ maxUpload }}. For a larger
                file, put it in <code>{{ folder }}</code> with your host's file
                manager or FTP, then reload this page.
            </p>

            <ul v-if="placed.length" class="divide-y rounded-md border">
                <li
                    v-for="file in placed"
                    :key="file.name"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                >
                    <span class="min-w-0 truncate text-sm">
                        {{ file.name }}
                        <span class="text-muted-foreground">
                            ({{ megabytes(file.size) }} MB)
                        </span>
                    </span>
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="chosen.processing"
                        @click="use(file.name)"
                    >
                        Use this file
                    </Button>
                </li>
            </ul>
        </section>

        <section v-if="props.imports.length" class="space-y-2">
            <h2 class="text-sm font-medium">Earlier imports</h2>
            <ul class="divide-y border-y text-sm">
                <li
                    v-for="item in props.imports"
                    :key="item.id"
                    class="flex flex-wrap items-baseline gap-x-4 gap-y-1 py-2"
                >
                    <Link
                        :href="show(item.id)"
                        class="underline underline-offset-4"
                    >
                        {{ item.fileName }}
                    </Link>
                    <span>{{ words[item.status] ?? item.status }}</span>
                    <span
                        v-if="item.startedAt"
                        class="ml-auto text-muted-foreground"
                    >
                        {{ formatTime(item.startedAt) }}
                    </span>
                </li>
            </ul>
        </section>
    </PageBody>
</template>
