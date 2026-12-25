<script setup lang="ts">
/**
 * What can be done to the entries ticked in a list. The server asks about each
 * one on its own and says which it left as they were.
 */
import { router } from '@inertiajs/vue3';
import { RotateCcw, Trash2 } from '@lucide/vue';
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
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { destroy, restore, trash } from '@/routes/admin/models/entries/bulk';

const props = defineProps<{
    modelId: number;
    ids: number[];
    inTrash: boolean;
    /** Whether any ticked entry may be restored or deleted by this account. */
    mayRestore: boolean;
    mayDelete: boolean;
}>();

const emit = defineEmits<{ clear: [] }>();

const running = ref(false);
const confirming = ref(false);

function run(url: string) {
    router.post(
        url,
        { ids: props.ids },
        {
            preserveScroll: true,
            onStart: () => {
                running.value = true;
            },
            onSuccess: () => emit('clear'),
            onFinish: () => {
                running.value = false;
                confirming.value = false;
            },
        },
    );
}
</script>

<template>
    <div
        class="flex flex-wrap items-center gap-3 rounded-lg border bg-muted/40 px-4 py-2"
    >
        <span class="text-sm font-medium">{{ ids.length }} selected</span>

        <template v-if="inTrash">
            <Button
                v-if="mayRestore"
                size="sm"
                variant="outline"
                :disabled="running"
                @click="run(restore(modelId).url)"
            >
                <RotateCcw />
                Restore
            </Button>
            <Button
                v-if="mayDelete"
                size="sm"
                variant="ghost"
                class="text-destructive"
                :disabled="running"
                @click="confirming = true"
            >
                <Trash2 />
                Delete for good
            </Button>
        </template>
        <Button
            v-else
            size="sm"
            variant="outline"
            :disabled="running"
            @click="run(trash(modelId).url)"
        >
            <Trash2 />
            Move to trash
        </Button>

        <Button size="sm" variant="ghost" @click="emit('clear')">
            Clear selection
        </Button>
        <Spinner v-if="running" />

        <Dialog v-model:open="confirming">
            <DialogContent>
                <DialogHeader class="space-y-3">
                    <DialogTitle>
                        {{
                            ids.length === 1
                                ? 'Delete this entry for good?'
                                : `Delete ${ids.length} entries for good?`
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        Their values and history are removed. This can't be
                        undone.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="mt-6 gap-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        :disabled="running"
                        @click="run(destroy(modelId).url)"
                    >
                        <Spinner v-if="running" />
                        Delete for good
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
