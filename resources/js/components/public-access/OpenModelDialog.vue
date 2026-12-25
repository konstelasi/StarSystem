<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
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
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import { firstChoice } from '@/lib/publicAccess';
import type { PublicAccessModel } from '@/lib/publicAccess';
import { update } from '@/routes/admin/public-access';

const props = defineProps<{ model: PublicAccessModel }>();

const open = defineModel<boolean>('open', { default: false });

/** A radio can't hold null, so "none" stands for a model without a box. */
const NONE = 'none';

const form = useForm<{ published_field: string | null }>({
    published_field: null,
});

watch(
    open,
    (isOpen) => {
        if (isOpen) {
            form.clearErrors();
            form.published_field = firstChoice(props.model);
        }
    },
    { immediate: true },
);

const fields = computed(() =>
    new Intl.ListFormat('en').format(props.model.fields),
);

const unchanged = computed(
    () =>
        props.model.public &&
        form.published_field === props.model.published_field,
);

function save() {
    form.put(update(props.model.id).url, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto">
            <form class="grid gap-5" @submit.prevent="save">
                <DialogHeader class="space-y-3">
                    <DialogTitle>{{
                        model.public
                            ? `What publishes an entry of ${model.label}?`
                            : `Open ${model.label} to everyone?`
                    }}</DialogTitle>
                    <DialogDescription>
                        Anyone will be able to read its published entries
                        without signing in, on the website and through the
                        content API.
                        <template v-if="model.fields.length > 0">
                            They get every field, which here means
                            {{ fields }}.
                        </template>
                    </DialogDescription>
                </DialogHeader>

                <div class="grid gap-2">
                    <p id="published-box" class="text-sm font-medium">
                        Published box
                    </p>
                    <RadioGroup
                        :model-value="form.published_field ?? NONE"
                        class="gap-1"
                        aria-labelledby="published-box"
                        @update:model-value="
                            (value) =>
                                (form.published_field =
                                    value === NONE ? null : String(value))
                        "
                    >
                        <Label
                            v-for="box in model.checkboxes"
                            :key="box.uuid"
                            class="flex items-start gap-3 py-1.5 font-normal"
                        >
                            <RadioGroupItem
                                :value="box.uuid"
                                :disabled="box.problem !== null"
                                class="mt-0.5"
                            />
                            <span class="grid gap-0.5">
                                <span
                                    :class="{
                                        'text-muted-foreground':
                                            box.problem !== null,
                                    }"
                                    >{{ box.label }}</span
                                >
                                <span
                                    class="text-xs leading-normal text-muted-foreground"
                                    >{{
                                        box.problem ??
                                        'An entry is public only while this is ticked.'
                                    }}</span
                                >
                            </span>
                        </Label>
                        <Label
                            class="flex items-start gap-3 py-1.5 font-normal"
                        >
                            <RadioGroupItem :value="NONE" class="mt-0.5" />
                            <span class="grid gap-0.5">
                                <span>None</span>
                                <span
                                    class="text-xs leading-normal text-muted-foreground"
                                    >Every entry outside the trash is public, so
                                    this model has no drafts.</span
                                >
                            </span>
                        </Label>
                    </RadioGroup>
                    <InputError :message="form.errors.published_field" />
                </div>

                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary"
                            >Cancel</Button
                        >
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="form.processing || unchanged"
                    >
                        <Spinner v-if="form.processing" />
                        {{ model.public ? 'Save' : 'Open to everyone' }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
