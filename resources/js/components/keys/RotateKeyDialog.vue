<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { RefreshCw } from '@lucide/vue';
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
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import { rotate } from '@/routes/admin/keys';

const props = defineProps<{
    apiKey: { id: number; name: string };
    /** Whether an older secret is still working, which this would stop. */
    overlapping: boolean;
}>();

const open = ref(false);
const processing = ref(false);
const overlap = ref('1440');

const choices = [
    { value: '1440', label: 'For 24 more hours' },
    { value: '10080', label: 'For 7 more days' },
    { value: '60', label: 'For 1 more hour' },
    { value: '0', label: 'Not at all, because it may have leaked' },
];

function send() {
    router.post(
        rotate(props.apiKey.id).url,
        { overlap: Number(overlap.value) },
        {
            onStart: () => (processing.value = true),
            onSuccess: () => (open.value = false),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="secondary">
                <RefreshCw />
                New secret
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader class="space-y-3">
                <DialogTitle>New secret for {{ apiKey.name }}</DialogTitle>
                <DialogDescription>
                    The new secret works at once and is shown one time. Put it
                    in the app before the old one stops.
                    <template v-if="overlapping">
                        The secret from before the last change is still working
                        and stops now.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <fieldset class="grid gap-3">
                <legend class="mb-3 text-sm font-medium">
                    How long should the current secret go on working?
                </legend>
                <RadioGroup v-model="overlap" class="grid gap-2.5">
                    <Label
                        v-for="choice in choices"
                        :key="choice.value"
                        class="flex items-center gap-2 font-normal"
                    >
                        <RadioGroupItem :value="choice.value" />
                        {{ choice.label }}
                    </Label>
                </RadioGroup>
            </fieldset>

            <DialogFooter class="mt-4 gap-2">
                <DialogClose as-child>
                    <Button type="button" variant="secondary">Cancel</Button>
                </DialogClose>
                <Button type="button" :disabled="processing" @click="send">
                    <Spinner v-if="processing" />
                    Make a new secret
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
