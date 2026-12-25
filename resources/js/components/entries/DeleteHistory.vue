<script setup lang="ts">
/**
 * Removes every kept version of one entry, for when an old one holds something
 * that must not be kept, such as someone's phone number.
 */
import { router } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { destroy } from '@/routes/admin/models/entries/versions';

const props = defineProps<{
    modelId: number;
    entryId: number;
    /** How many older versions are kept. */
    count: number;
}>();

const emit = defineEmits<{ deleted: [] }>();

const open = ref(false);
const running = ref(false);

function remove() {
    router.delete(destroy({ model: props.modelId, entry: props.entryId }).url, {
        // The form keeps what was typed into it.
        preserveState: true,
        preserveScroll: true,
        onStart: () => {
            running.value = true;
        },
        onSuccess: () => {
            open.value = false;
            emit('deleted');
        },
        onFinish: () => {
            running.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button size="sm" variant="ghost" class="text-destructive">
                <Trash2 />
                Delete this entry's history
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader class="space-y-3">
                <DialogTitle>Delete this entry's history?</DialogTitle>
                <DialogDescription>
                    {{
                        count === 1
                            ? 'The 1 older version is removed.'
                            : `All ${count} older versions are removed.`
                    }}
                    Nobody can see or restore what the entry held before, or who
                    saved it. The entry as it is now stays. This can't be
                    undone, and backups made earlier still hold the old
                    versions.
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="mt-6 gap-2">
                <DialogClose as-child>
                    <Button type="button" variant="secondary">Cancel</Button>
                </DialogClose>
                <Button
                    variant="destructive"
                    :disabled="running"
                    @click="remove"
                >
                    <Spinner v-if="running" />
                    Delete history
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
