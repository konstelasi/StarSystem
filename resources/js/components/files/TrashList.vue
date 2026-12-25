<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import FileThumb from '@/components/files/FileThumb.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import {
    FileApiError,
    formatSize,
    listFiles,
    purgeFile,
    restoreFile,
} from '@/lib/files';
import type { StoredFile } from '@/types/files';

/**
 * The deleted files that still wait to be removed for good, each to be
 * restored or removed now.
 */
const emit = defineEmits<{ close: [] }>();

const files = ref<StoredFile[]>([]);
const cursor = ref<string | null>(null);
const days = ref<number | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);
const busy = ref<string | null>(null);
const removing = ref<StoredFile | null>(null);

const message = (e: unknown, otherwise: string) =>
    e instanceof FileApiError ? e.message : otherwise;

async function load() {
    loading.value = true;
    error.value = null;

    try {
        const page = await listFiles({ trashed: true, cursor: cursor.value });
        files.value.push(...page.data);
        cursor.value = page.nextCursor;
        days.value = page.trashDays;
    } catch (e) {
        error.value = message(e, 'The trash could not be loaded.');
    } finally {
        loading.value = false;
    }
}

async function act(file: StoredFile, action: 'restore' | 'purge') {
    busy.value = file.uuid;

    try {
        await (action === 'restore' ? restoreFile : purgeFile)(file.uuid);
        files.value = files.value.filter((other) => other.uuid !== file.uuid);
        removing.value = null;
        toast.success(
            action === 'restore'
                ? `"${file.name}" was restored.`
                : `"${file.name}" was removed for good.`,
        );
    } catch (e) {
        toast.error(message(e, 'That did not work.'));
    } finally {
        busy.value = null;
    }
}

const formatDate = (iso: string | null) =>
    iso === null ? '' : new Date(iso).toLocaleDateString();

onMounted(load);
</script>

<template>
    <section class="grid gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <Button variant="outline" size="sm" @click="emit('close')">
                <ArrowLeft /> Back to files
            </Button>
            <p v-if="days !== null" class="text-sm text-muted-foreground">
                A file here is removed for good {{ days }} days after it was
                deleted.
            </p>
        </div>

        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
        <p
            v-else-if="!loading && files.length === 0"
            class="rounded-xl border border-dashed px-4 py-12 text-center text-sm text-muted-foreground"
        >
            The trash is empty.
        </p>

        <ul v-if="files.length > 0" class="divide-y rounded-lg border">
            <li
                v-for="file in files"
                :key="file.uuid"
                class="flex flex-wrap items-center gap-3 px-3 py-2"
            >
                <FileThumb
                    :file="file"
                    class="size-10 shrink-0 rounded [&_span]:hidden [&_svg]:size-5"
                />
                <div class="min-w-40 flex-1">
                    <p class="truncate text-sm">{{ file.name }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ formatSize(file.size) }}, deleted
                        {{ formatDate(file.deletedAt) }}
                    </p>
                </div>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="busy === file.uuid"
                    @click="act(file, 'restore')"
                >
                    Restore
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    class="text-destructive"
                    :disabled="busy === file.uuid"
                    @click="removing = file"
                >
                    Delete for good
                </Button>
            </li>
        </ul>

        <div class="flex justify-center">
            <Spinner v-if="loading" class="size-5" />
            <Button v-else-if="cursor" variant="outline" @click="load">
                Load more
            </Button>
        </div>

        <Dialog
            :open="removing !== null"
            @update:open="(open) => !open && (removing = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle
                        >Delete "{{ removing?.name }}" for good?</DialogTitle
                    >
                    <DialogDescription>
                        It can't be restored after this.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        :disabled="busy !== null"
                        @click="removing && act(removing, 'purge')"
                    >
                        Delete for good
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </section>
</template>
