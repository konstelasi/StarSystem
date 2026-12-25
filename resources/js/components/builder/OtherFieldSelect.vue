<script setup lang="ts">
import { computed } from 'vue';
import { useBuilderContext } from '@/components/builder/context';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { asString } from '@/fields/support';

/**
 * Picks another text field of this model, stored by its uuid so that renaming
 * the field doesn't break it.
 */
const props = defineProps<{
    id: string;
    modelValue: unknown;
    describedBy?: string;
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string | null] }>();

const { builder } = useBuilderContext();

// Select items can't have an empty value.
const NONE = '__none__';

const chosen = computed(() => asString(props.modelValue) || NONE);

const choices = computed(() =>
    builder.schema.value.fields.filter(
        (field) =>
            field.type === 'text' &&
            field.uuid !== builder.selectedField.value?.uuid,
    ),
);

// A field that was removed or changed its type stays visible until another
// is picked, because the save is refused while it is chosen.
const gone = computed(
    () =>
        chosen.value !== NONE &&
        !choices.value.some((field) => field.uuid === chosen.value),
);
</script>

<template>
    <Select
        :model-value="chosen"
        @update:model-value="
            emit('update:modelValue', $event === NONE ? null : asString($event))
        "
    >
        <SelectTrigger :id="id" class="w-full" :aria-describedby="describedBy">
            <SelectValue />
        </SelectTrigger>
        <SelectContent>
            <SelectItem :value="NONE">No other field</SelectItem>
            <SelectItem
                v-for="field in choices"
                :key="field.uuid"
                :value="field.uuid"
            >
                {{ field.label || field.key }}
            </SelectItem>
            <SelectItem v-if="gone" :value="chosen" disabled>
                A field that isn't available
            </SelectItem>
        </SelectContent>
    </Select>
</template>
