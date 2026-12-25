<script setup lang="ts">
import { router } from '@inertiajs/vue3';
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
import { destroy } from '@/routes/admin/ai-apps';

const props = defineProps<{ app: { id: number; name: string } }>();

const open = ref(false);
const processing = ref(false);

function send() {
    router.delete(destroy(props.app.id).url, {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => {
            processing.value = false;
            open.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button
                variant="ghost"
                size="sm"
                class="text-destructive"
                :aria-label="`Disconnect ${app.name}`"
            >
                Disconnect
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader class="space-y-3">
                <DialogTitle>Disconnect {{ app.name }}?</DialogTitle>
                <DialogDescription>
                    It is refused from its next request on. What it wrote stays.
                    To let it in again, connect it from the app like the first
                    time.
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="mt-6 gap-2">
                <DialogClose as-child>
                    <Button type="button" variant="secondary">Cancel</Button>
                </DialogClose>
                <Button
                    type="button"
                    variant="destructive"
                    :disabled="processing"
                    @click="send"
                >
                    <Spinner v-if="processing" />
                    Disconnect
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
