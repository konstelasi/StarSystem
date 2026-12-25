<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';

defineProps<{ message: string }>();
</script>

<template>
    <Head title="This app can't be connected">
        <meta head-key="referrer" name="referrer" content="no-referrer" />
    </Head>

    <PageBody>
        <PageHeader title="This app can't be connected" />

        <div class="grid max-w-prose gap-4 text-sm">
            <p>{{ message }}</p>
            <p class="text-muted-foreground">
                Nothing was changed, and the app got no access. If you didn't
                just try to connect an app yourself, somebody may have sent you
                here on purpose, and you can close this page.
            </p>
            <div>
                <Button variant="secondary" as-child>
                    <Link :href="dashboard()">Go to the dashboard</Link>
                </Button>
            </div>
        </div>
    </PageBody>
</template>
