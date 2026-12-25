<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Ban } from '@lucide/vue';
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
import { revoke } from '@/routes/admin/keys';

const props = defineProps<{ apiKey: { id: number; name: string } }>();

const open = ref(false);
const processing = ref(false);

function send() {
    router.delete(revoke(props.apiKey.id).url, {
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
            <Button variant="outline" class="text-destructive">
                <Ban />
                Revoke
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader class="space-y-3">
                <DialogTitle>Revoke {{ apiKey.name }}?</DialogTitle>
                <DialogDescription>
                    Every app using this key is refused from its next request
                    on. This can't be undone. The key stays in the list, because
                    entries it created name it as their author.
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
                    Revoke
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
