<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { ref, watch } from 'vue';
import ModelController from '@/actions/App/Http/Controllers/Admin/ModelController';
import InputError from '@/components/InputError.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    model: { id: number; label: string };
}>();

const open = ref(false);
const name = ref('');

watch(open, () => {
    name.value = '';
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="ghost" size="sm" class="text-destructive">
                <Trash2 />
                <span class="max-sm:sr-only">Delete</span>
            </Button>
        </DialogTrigger>
        <DialogContent>
            <Form
                v-bind="ModelController.destroy.form(model.id)"
                v-slot="{ errors, processing }"
            >
                <DialogHeader class="space-y-3">
                    <DialogTitle>Delete {{ model.label }}?</DialogTitle>
                    <DialogDescription>
                        Every entry in this model is removed in the background.
                        This can't be undone.
                    </DialogDescription>
                </DialogHeader>

                <div class="mt-4 grid gap-2">
                    <Label :for="`delete-model-${props.model.id}`">
                        Type {{ model.label }} to confirm
                    </Label>
                    <Input
                        :id="`delete-model-${props.model.id}`"
                        name="name"
                        v-model="name"
                        autocomplete="off"
                    />
                    <InputError :message="errors.name" />
                </div>

                <DialogFooter class="mt-6 gap-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="
                            processing || name.trim() !== model.label.trim()
                        "
                    >
                        <Spinner v-if="processing" />
                        Delete
                    </Button>
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
