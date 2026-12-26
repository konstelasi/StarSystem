<script setup lang="ts">
/**
 * What can be done to the entries ticked in a list. The server asks about each
 * one on its own and says which it left as they were.
 */
import { router } from '@inertiajs/vue3';
import { Eye, EyeOff, RotateCcw, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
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
    destroy,
    publish,
    restore,
    trash,
    unpublish,
} from '@/routes/admin/models/entries/bulk';

const props = defineProps<{
    modelId: number;
    /** The ticked entries, each with the version the list shows. */
    entries: { id: number; version: number }[];
    inTrash: boolean;
    /** Whether any ticked entry may be restored or deleted by this account. */
    mayRestore: boolean;
    mayDelete: boolean;
    mayTrash: boolean;
    /** How many ticked drafts this account may put online. */
    drafts: number;
    /** How many ticked published entries it may take offline. */
    online: number;
}>();

const emit = defineEmits<{ start: []; clear: [] }>();

const running = ref(false);
const confirming = ref(false);
/** Which of the two is being confirmed, kept while its dialog closes. */
const publishing = ref(true);
const confirmingState = ref(false);

const ids = computed(() => props.entries.map((entry) => entry.id));

/** What visitors will notice, said with the count before it happens. */
const question = computed(() => {
    const count = publishing.value ? props.drafts : props.online;
    const others = props.entries.length - count;
    const entries = count === 1 ? '1 entry' : `${count} entries`;
    const them = count === 1 ? 'it' : 'them';

    const effect = publishing.value
        ? `Visitors can see ${them} at once. An entry that can't be published stays a draft, and the list says why.`
        : `Visitors stop seeing ${them} at once. An entry that can't be taken offline stays online, and the list says why.`;
    const rest =
        others === 0
            ? ''
            : others === 1
              ? ' The other entry you selected is left as it is.'
              : ` The other ${others} entries you selected are left as they are.`;

    return {
        title: publishing.value
            ? `Publish ${entries}?`
            : `Take ${entries} offline?`,
        description: effect + rest,
        confirm: publishing.value ? 'Publish' : 'Take offline',
    };
});

function ask(toPublish: boolean) {
    publishing.value = toPublish;
    confirmingState.value = true;
}

function run(url: string, data: Parameters<typeof router.post>[1]) {
    router.post(url, data, {
        preserveScroll: true,
        onStart: () => {
            running.value = true;
            emit('start');
        },
        onSuccess: () => emit('clear'),
        onFinish: () => {
            running.value = false;
            confirming.value = false;
            confirmingState.value = false;
        },
    });
}

function changeState() {
    const route = publishing.value ? publish : unpublish;

    run(route(props.modelId).url, { entries: props.entries });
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
                @click="run(restore(modelId).url, { ids })"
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
        <template v-else>
            <Button
                v-if="drafts > 0"
                size="sm"
                variant="outline"
                :disabled="running"
                @click="ask(true)"
            >
                <Eye />
                Publish
            </Button>
            <Button
                v-if="online > 0"
                size="sm"
                variant="outline"
                :disabled="running"
                @click="ask(false)"
            >
                <EyeOff />
                Take offline
            </Button>
            <Button
                v-if="mayTrash"
                size="sm"
                variant="outline"
                :disabled="running"
                @click="run(trash(modelId).url, { ids })"
            >
                <Trash2 />
                Move to trash
            </Button>
        </template>

        <Button size="sm" variant="ghost" @click="emit('clear')">
            Clear selection
        </Button>
        <Spinner v-if="running" />

        <Dialog v-model:open="confirmingState">
            <DialogContent>
                <DialogHeader class="space-y-3">
                    <DialogTitle>{{ question.title }}</DialogTitle>
                    <DialogDescription>
                        {{ question.description }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="mt-6 gap-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button :disabled="running" @click="changeState">
                        <Spinner v-if="running" />
                        {{ question.confirm }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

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
                        @click="run(destroy(modelId).url, { ids })"
                    >
                        <Spinner v-if="running" />
                        Delete for good
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
