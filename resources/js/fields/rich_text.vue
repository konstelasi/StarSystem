<script setup lang="ts">
import { defineAsyncComponent, useTemplateRef } from 'vue';
import WritingHelp from '@/components/ai/WritingHelp.vue';
import { loadRichText } from '@/fields/editors/richText/load';
import RichTextEditor from '@/fields/editors/RichTextEditor.vue';
import FieldShell from '@/fields/parts/FieldShell.vue';
import { asString } from '@/fields/support';
import type { FieldRendererProps } from '@/fields/support';

defineProps<FieldRendererProps>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const editor = useTemplateRef<InstanceType<typeof RichTextEditor>>('editor');

const FormattedText = defineAsyncComponent(
    async () => (await loadRichText()).FormattedText,
);
</script>

<template>
    <FieldShell
        v-slot="{ id, labelId, describedBy, invalid }"
        :field="field"
        :error="error"
    >
        <RichTextEditor
            :id="id"
            ref="editor"
            :model-value="asString(modelValue)"
            :disabled="disabled"
            :invalid="invalid"
            :described-by="describedBy"
            :labelled-by="labelId"
            @update:model-value="emit('update:modelValue', $event)"
        />
        <WritingHelp
            :field="field"
            :text="asString(modelValue)"
            :disabled="disabled"
            @accept="editor?.replace($event)"
        >
            <template #preview="{ html }">
                <FormattedText :html="html" />
            </template>
        </WritingHelp>
    </FieldShell>
</template>
