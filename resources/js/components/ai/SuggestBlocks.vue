<script setup lang="ts">
import { Sparkles } from '@lucide/vue';
import { computed, defineAsyncComponent, ref } from 'vue';
import FieldTypeIcon from '@/components/builder/FieldTypeIcon.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { loadRichText } from '@/fields/editors/richText/load';
import { askAi } from '@/lib/ai';
import type { SuggestedBlock } from '@/lib/blocks';
import { blocks as blocksRoute } from '@/routes/admin/ai/help';
import type { BlockTypeJson } from '@/types/schema';

/**
 * Proposes the blocks of an empty page from a few words about it. The answer
 * is only read here. The blocks field adds it to the form when asked to.
 */
const props = defineProps<{
    model: number;
    /** The blocks field, by uuid. */
    field: string;
    types: BlockTypeJson[];
    /** Whether to show the button. The dialog outlives it while it closes. */
    button: boolean;
}>();

const emit = defineEmits<{
    add: [blocks: SuggestedBlock[]];
    closeAutoFocus: [event: Event];
}>();

const FormattedText = defineAsyncComponent(
    async () => (await loadRichText()).FormattedText,
);

const open = ref(false);
const request = ref('');
const proposal = ref<SuggestedBlock[] | null>(null);
const asking = ref(false);
const error = ref('');

/** The proposed blocks with their texts in the order the type lists them. */
const preview = computed(() =>
    (proposal.value ?? []).map((block) => {
        const type = props.types.find((known) => known.key === block.type);

        return {
            label: type?.label ?? block.type,
            icon: type?.icon,
            texts: (type?.fields ?? [])
                .filter((value) => block.data[value.key] !== undefined)
                .map((value) => ({
                    key: value.key,
                    label: value.label,
                    rich: value.type === 'rich_text',
                    text: block.data[value.key],
                })),
        };
    }),
);

async function ask() {
    if (asking.value || request.value.trim() === '') {
        return;
    }

    asking.value = true;
    error.value = '';

    try {
        const answer = await askAi<{ blocks: SuggestedBlock[] }>(
            blocksRoute(props.model).url,
            { field: props.field, request: request.value },
        );
        proposal.value = answer.blocks;
    } catch (e) {
        error.value = e instanceof Error ? e.message : 'No answer came back.';
    } finally {
        asking.value = false;
    }
}

function cancel() {
    open.value = false;
    proposal.value = null;
    error.value = '';
}

function add() {
    if (proposal.value === null) {
        return;
    }

    emit('add', proposal.value);
    cancel();
    request.value = '';
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger v-if="button" as-child>
            <Button type="button" variant="outline" class="h-11 sm:h-9">
                <Sparkles />
                Suggest a page
            </Button>
        </DialogTrigger>
        <DialogContent
            class="max-h-[85svh] overflow-y-auto sm:max-w-xl"
            @close-auto-focus="emit('closeAutoFocus', $event)"
        >
            <DialogHeader>
                <DialogTitle>What is this page about?</DialogTitle>
                <DialogDescription>
                    The answer goes to your AI provider. Nothing is saved until
                    you save the entry.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-2" @submit.prevent="ask">
                <Label :for="`suggest-${field}`" class="sr-only">
                    What is this page about?
                </Label>
                <Textarea
                    :id="`suggest-${field}`"
                    v-model="request"
                    rows="3"
                    maxlength="2000"
                    placeholder="Our bakery in Bandung. We bake sourdough, and people can order by phone."
                    :disabled="asking"
                />
                <InputError :message="error" />
                <div v-if="proposal === null">
                    <Button
                        type="submit"
                        :disabled="asking || request.trim() === ''"
                    >
                        <Spinner v-if="asking" />
                        Suggest
                    </Button>
                </div>
            </form>

            <div aria-live="polite">
                <ul v-if="proposal" class="divide-y rounded-md border">
                    <li
                        v-for="(block, index) in preview"
                        :key="index"
                        class="grid gap-2 p-3"
                    >
                        <p class="flex items-center gap-2 text-sm font-medium">
                            <FieldTypeIcon
                                :name="block.icon"
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            {{ block.label }}
                        </p>
                        <div
                            v-for="value in block.texts"
                            :key="value.key"
                            class="grid min-w-0 gap-0.5 text-sm"
                        >
                            <span class="text-muted-foreground">{{
                                value.label
                            }}</span>
                            <FormattedText
                                v-if="value.rich"
                                :html="value.text"
                            />
                            <p v-else class="break-words whitespace-pre-line">
                                {{ value.text }}
                            </p>
                        </div>
                    </li>
                </ul>
            </div>

            <DialogFooter v-if="proposal">
                <Button type="button" variant="ghost" @click="cancel">
                    Cancel
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="asking || request.trim() === ''"
                    @click="ask"
                >
                    <Spinner v-if="asking" />
                    Try again
                </Button>
                <Button type="button" :disabled="asking" @click="add">
                    Add these blocks
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
