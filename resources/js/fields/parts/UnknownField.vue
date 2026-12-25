<script setup lang="ts">
import { computed } from 'vue';
import { valueText } from '@/fields/display';
import FieldShell from '@/fields/parts/FieldShell.vue';
import type { FieldRendererProps } from '@/fields/support';
import { neededModule } from '@/lib/missingModules';

/**
 * A field whose type isn't there, as when its module is switched off. The
 * value is shown as text, and saving the entry leaves it as it is.
 */
const props = defineProps<FieldRendererProps>();
defineEmits<{ 'update:modelValue': [value: unknown] }>();

const text = computed(() => valueText(props.field, props.modelValue));
</script>

<template>
    <FieldShell
        v-slot="{ id }"
        :field="field"
        :error="error"
        label-mode="group"
    >
        <p
            v-if="text"
            :id="id"
            class="rounded-md border bg-muted/50 px-3 py-2 text-sm break-words whitespace-pre-line"
        >
            {{ text }}
        </p>
        <p class="text-sm text-muted-foreground">
            {{ neededModule(field.type) }} is needed to change this.
        </p>
    </FieldShell>
</template>
