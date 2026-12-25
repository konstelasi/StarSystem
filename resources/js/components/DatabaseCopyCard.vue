<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { copy } from '@/routes/admin/updates';

type LastCopy = {
    state: 'running' | 'finished' | 'failed';
    started: string;
    at: string;
} | null;

const page = usePage();
const error = computed(
    () => (page.props.errors as Record<string, string>).copy,
);
const last = computed(() => page.props.lastCopy as LastCopy);

// The browser shows a broken download as a finished one, so the page asks the
// server how it went. After a click, what's there is the copy before until a
// newer one appears.
const before = ref<string | null>(null);
const waiting = ref(false);
let asked = 0;
let timer: ReturnType<typeof setInterval> | undefined;

const stop = () => {
    clearInterval(timer);
    timer = undefined;
    waiting.value = false;
};

const ask = () =>
    router.reload({
        only: ['lastCopy'],
        onSuccess: () => {
            asked++;

            const appeared =
                last.value !== null && last.value.started !== before.value;

            if (appeared) {
                waiting.value = false;
            }

            // A minute without a new one means none was started.
            if (
                (appeared && last.value?.state !== 'running') ||
                (!appeared && asked >= 12)
            ) {
                stop();
            }
        },
    });

const watch = () => {
    stop();
    asked = 0;
    timer = setInterval(ask, 5000);
};

const download = () => {
    before.value = last.value?.started ?? null;
    watch();
    waiting.value = true;
};

onMounted(() => {
    if (last.value?.state === 'running') {
        watch();
    }
});
onBeforeUnmount(stop);

const formatTime = (iso: string) => new Date(iso).toLocaleString();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>Copy of your database</CardTitle>
            <CardDescription>
                Your entries, models, settings and accounts in one file.
                Uploaded pictures and files are not in it. Copy the folder
                "storage" for those.
            </CardDescription>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <p class="text-sm text-muted-foreground">
                Keep the file somewhere safe. It holds email addresses and
                scrambled passwords.
            </p>
            <!-- A plain link, because an Inertia visit can't save a file. No
                 download attribute, or a password prompt on the way would be
                 saved as the file. -->
            <Button as-child variant="outline" class="self-start">
                <a
                    :href="copy.url()"
                    data-test="database-copy"
                    @click="download"
                >
                    <Download />
                    Download a copy
                </a>
            </Button>
            <InputError :message="error" />
            <div role="status" data-test="last-copy">
                <p v-if="waiting || last?.state === 'running'" class="text-sm">
                    The copy is being made. Keep this page open to see whether
                    it finishes.
                </p>
                <p v-else-if="last?.state === 'finished'" class="text-sm">
                    The last copy is complete. It was made on
                    {{ formatTime(last.at) }}.
                </p>
                <p
                    v-else-if="last?.state === 'failed'"
                    class="text-sm text-destructive"
                >
                    The last copy did not finish, so the file you got is not a
                    backup. Delete it and export the database in your host's
                    control panel.
                </p>
            </div>
            <p class="text-sm text-muted-foreground">
                If the download breaks off, the site is too large for this.
                Export it in your host's control panel instead.
            </p>
        </CardContent>
    </Card>
</template>
