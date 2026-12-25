<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Copy } from '@lucide/vue';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ModelTransferController from '@/actions/App/Http/Controllers/Admin/ModelTransferController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';

const props = defineProps<{
    /** What to paste into an AI assistant. */
    assistantText: string | null;
}>();

const open = defineModel<boolean>('open', { default: false });

const slug = ref('');
const label = ref('');
const text = ref('');
// The instructions are shown to select by hand when copying is refused.
const showText = ref(false);

async function copy() {
    try {
        await navigator.clipboard.writeText(props.assistantText ?? '');
        toast.success('Instructions copied.');
    } catch {
        showText.value = true;
        toast.error('Your browser blocked copying. Select the text instead.');
    }
}

watch(open, (isOpen) => {
    if (isOpen) {
        slug.value = '';
        label.value = '';
        text.value = '';
        showText.value = false;
    }
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90svh] overflow-y-auto">
            <Form
                v-bind="ModelTransferController.import.form()"
                class="grid gap-4"
                v-slot="{ errors, processing }"
            >
                <DialogHeader>
                    <DialogTitle>Import a model</DialogTitle>
                    <DialogDescription>
                        A schema file exported from this or another site, or an
                        answer from your AI assistant. Leave the name and
                        address name blank to use the ones it gives.
                    </DialogDescription>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="import-model-file">Schema file</Label>
                    <Input
                        id="import-model-file"
                        name="file"
                        type="file"
                        accept=".json,application/json"
                    />
                    <InputError
                        :message="
                            errors.file === errors.text
                                ? undefined
                                : errors.file
                        "
                    />
                </div>

                <div v-if="assistantText" class="grid gap-2">
                    <Label for="import-model-text">
                        Or let your AI assistant write it
                    </Label>
                    <ol class="grid list-decimal gap-2 pl-5 text-sm">
                        <li>
                            Copy the instructions and paste them into ChatGPT,
                            Claude or another assistant.
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                class="mt-1"
                                @click="copy"
                            >
                                <Copy />
                                Copy instructions
                            </Button>
                        </li>
                        <li>
                            Tell it what you want to keep, such as "a menu with
                            dishes, prices and photos".
                        </li>
                        <li>Paste its answer here.</li>
                    </ol>
                    <Textarea
                        v-if="showText"
                        :model-value="assistantText"
                        readonly
                        rows="6"
                        aria-label="Instructions for your assistant"
                    />
                    <Textarea
                        id="import-model-text"
                        name="text"
                        v-model="text"
                        rows="6"
                        class="max-h-48 font-mono text-xs"
                        spellcheck="false"
                    />
                    <InputError :message="errors.text" />
                </div>

                <div class="grid gap-2">
                    <Label for="import-model-label">Name (optional)</Label>
                    <Input
                        id="import-model-label"
                        name="label"
                        v-model="label"
                    />
                    <InputError :message="errors.label" />
                </div>

                <div class="grid gap-2">
                    <Label for="import-model-slug"
                        >Address name (optional)</Label
                    >
                    <Input id="import-model-slug" name="slug" v-model="slug" />
                    <InputError :message="errors.slug" />
                </div>

                <div class="flex items-start gap-2">
                    <Checkbox
                        id="import-model-leave-out"
                        name="leave_out_links"
                        value="1"
                    />
                    <Label for="import-model-leave-out" class="leading-normal">
                        Leave out links to models that aren't here
                    </Label>
                </div>

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        @click="open = false"
                    >
                        Cancel
                    </Button>
                    <Button type="submit" :disabled="processing">
                        <Spinner v-if="processing" />
                        Import
                    </Button>
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
