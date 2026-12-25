<script setup lang="ts">
import { Sparkles } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useBuilderContext } from '@/components/builder/context';
import FieldTypeIcon from '@/components/builder/FieldTypeIcon.vue';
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
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { askAi, useAiHelp } from '@/lib/ai';
import { fields as fieldsRoute } from '@/routes/admin/ai/help';
import type { FieldSpecJson } from '@/types/schema';

/**
 * Describe the entries in words and pick from the proposed fields. The ones
 * kept join the builder as unsaved changes, so the model itself changes only
 * when the person saves it.
 */
const { builder, modelId, announce } = useBuilderContext();
const available = useAiHelp();

type Proposal = {
    fields: FieldSpecJson[];
    notes: string[];
    uncovered: string[];
};

const open = ref(false);
const description = ref('');
const proposal = ref<Proposal | null>(null);
const kept = ref<string[]>([]);
const asking = ref(false);
const error = ref('');

const optionLabels = (field: FieldSpecJson): string => {
    const source = field.settings.options as
        | { options?: { label: string }[] }
        | undefined;

    return (source?.options ?? []).map((option) => option.label).join(', ');
};

/** The type, then what sets this field apart. */
const summary = (field: FieldSpecJson): string =>
    [
        builder.typeOf(field.type)?.label ?? field.type,
        field.required ? 'required' : '',
        optionLabels(field),
    ]
        .filter((part) => part !== '')
        .join(', ');

const addLabel = computed(() =>
    kept.value.length === 1 ? 'Add 1 field' : `Add ${kept.value.length} fields`,
);

async function ask() {
    asking.value = true;
    error.value = '';

    try {
        proposal.value = await askAi<Proposal>(fieldsRoute(modelId).url, {
            description: description.value,
            existing: builder.schema.value.fields.map((field) => field.label),
        });
        kept.value = proposal.value.fields.map((field) => field.uuid);
    } catch (e) {
        error.value = e instanceof Error ? e.message : 'No answer came back.';
    } finally {
        asking.value = false;
    }
}

function toggle(uuid: string, on: boolean) {
    kept.value = on
        ? [...kept.value, uuid]
        : kept.value.filter((item) => item !== uuid);
}

function add() {
    const fields = (proposal.value?.fields ?? []).filter((field) =>
        kept.value.includes(field.uuid),
    );

    builder.addFields(fields);
    announce(
        `${fields.length === 1 ? '1 field' : `${fields.length} fields`} added. They are not saved yet.`,
    );
    open.value = false;
    proposal.value = null;
    description.value = '';
}
</script>

<template>
    <Dialog v-if="available" v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="outline"><Sparkles /> Describe the fields</Button>
        </DialogTrigger>
        <DialogContent class="max-h-[85svh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>Describe what each entry holds</DialogTitle>
                <DialogDescription>
                    Your description and the names of this model and its fields
                    are sent to the site's AI provider. You choose which of the
                    proposed fields to add.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-2" @submit.prevent="ask">
                <Label for="ai-description" class="sr-only">Description</Label>
                <Textarea
                    id="ai-description"
                    v-model="description"
                    rows="3"
                    maxlength="2000"
                    placeholder="A menu with dishes, prices and photos"
                    :disabled="asking"
                />
                <InputError :message="error" />
                <div>
                    <Button
                        type="submit"
                        :variant="proposal ? 'outline' : 'default'"
                        :disabled="asking || description.trim() === ''"
                    >
                        <Spinner v-if="asking" />
                        {{ proposal ? 'Propose again' : 'Propose fields' }}
                    </Button>
                </div>
            </form>

            <div v-if="proposal" class="grid gap-3" aria-live="polite">
                <ul class="divide-y rounded-md border">
                    <li v-for="field in proposal.fields" :key="field.uuid">
                        <Label class="flex items-start gap-3 p-3 font-normal">
                            <Checkbox
                                class="mt-0.5"
                                :model-value="kept.includes(field.uuid)"
                                @update:model-value="
                                    (on) => toggle(field.uuid, on === true)
                                "
                            />
                            <FieldTypeIcon
                                :name="builder.typeOf(field.type)?.icon"
                                class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="grid min-w-0 gap-0.5">
                                <span class="font-medium">{{
                                    field.label
                                }}</span>
                                <span class="text-sm text-muted-foreground">{{
                                    summary(field)
                                }}</span>
                            </span>
                        </Label>
                    </li>
                </ul>

                <ul
                    v-if="proposal.notes.length || proposal.uncovered.length"
                    class="grid gap-1 text-sm text-muted-foreground"
                >
                    <li v-for="note in proposal.notes" :key="note">
                        {{ note }}
                    </li>
                    <li v-for="item in proposal.uncovered" :key="item">
                        Not covered by a field. {{ item }}
                    </li>
                </ul>
            </div>

            <DialogFooter v-if="proposal">
                <Button :disabled="kept.length === 0 || asking" @click="add">
                    {{ addLabel }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
