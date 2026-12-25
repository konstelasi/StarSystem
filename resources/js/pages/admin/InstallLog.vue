<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { installLog } from '@/routes/admin';

type Row = {
    id: number;
    at: string;
    /** Null when no one was signed in, as with owner recovery. */
    actor: string | null;
    label: string;
    subject: string | null;
    details: string[];
    ip: string | null;
};

const props = defineProps<{ rows: Row[]; nextCursor: string | null }>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Install log', href: installLog() }],
    },
});

const loading = ref(false);

function loadMore() {
    router.reload({
        data: { cursor: props.nextCursor },
        only: ['rows', 'nextCursor'],
        preserveUrl: true,
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
}
</script>

<template>
    <Head title="Install log" />

    <PageBody>
        <PageHeader
            title="Install log"
            description="Updates, modules, mail settings and account help, newest first. Only you can read this."
        />

        <p v-if="rows.length === 0" class="text-sm text-muted-foreground">
            Nothing recorded yet.
        </p>

        <div v-else class="data-table">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="py-2 pr-4">When</th>
                        <th class="py-2 pr-4">What happened</th>
                        <th class="py-2 pr-4 max-sm:hidden">Who</th>
                        <th class="py-2 max-md:hidden">Address</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.id" class="align-top">
                        <td class="py-2 pr-4 whitespace-nowrap">
                            {{ new Date(row.at).toLocaleString() }}
                        </td>
                        <td class="py-2 pr-4">
                            {{ row.label }}
                            <span
                                v-if="row.subject || row.details.length"
                                class="block text-muted-foreground"
                            >
                                {{
                                    [row.subject, ...row.details]
                                        .filter(Boolean)
                                        .join(', ')
                                }}
                            </span>
                        </td>
                        <td class="py-2 pr-4 max-sm:hidden">
                            {{ row.actor ?? 'Nobody signed in' }}
                        </td>
                        <td class="py-2 max-md:hidden">{{ row.ip }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="nextCursor">
            <Button variant="outline" :disabled="loading" @click="loadMore">
                <Spinner v-if="loading" />
                Load more
            </Button>
        </div>
    </PageBody>
</template>
