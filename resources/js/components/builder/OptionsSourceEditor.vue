<script setup lang="ts">
import { ArrowDown, ArrowUp, Plus, X } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { toOptionsSource } from '@/fields/support';
import { slugify } from '@/lib/modelSchema';
import type { OptionsSource } from '@/types/schema';

const props = defineProps<{ id: string; modelValue: unknown }>();
const emit = defineEmits<{ 'update:modelValue': [value: OptionsSource] }>();

const source = computed(() => toOptionsSource(props.modelValue));

// An earlier version could take the choices from a model or a module.
const unlisted = computed(() => {
    const kind = (props.modelValue as { kind?: unknown } | null)?.kind;

    return kind === 'model' || kind === 'hook';
});

const options = computed(() => source.value.options);

/**
 * Rows added here whose stored value still follows the label. Existing
 * choices keep their stored value, because entries already hold it.
 */
const autoValues = ref(new Set<number>());
const listEl = ref<HTMLElement | null>(null);

function emitOptions(next: { value: string; label: string }[]) {
    emit('update:modelValue', { kind: 'static', options: next });
}

function setLabel(index: number, label: string) {
    const next = options.value.map((option) => ({ ...option }));
    next[index].label = label;

    if (autoValues.value.has(index)) {
        next[index].value = slugify(label);
    }

    emitOptions(next);
}

function setValue(index: number, value: string) {
    autoValues.value.delete(index);
    const next = options.value.map((option) => ({ ...option }));
    next[index].value = value;
    emitOptions(next);
}

async function addOption() {
    autoValues.value.add(options.value.length);
    emitOptions([...options.value, { value: '', label: '' }]);
    await nextTick();
    listEl.value
        ?.querySelector<HTMLInputElement>('li:last-child input')
        ?.focus();
}

function removeOption(index: number) {
    autoValues.value = new Set(
        [...autoValues.value]
            .filter((item) => item !== index)
            .map((item) => (item > index ? item - 1 : item)),
    );
    emitOptions(options.value.filter((_, i) => i !== index));
}

function moveOption(index: number, delta: number) {
    const next = [...options.value];
    const [option] = next.splice(index, 1);
    next.splice(index + delta, 0, option);
    autoValues.value = new Set();
    emitOptions(next);
}

const duplicateValues = computed(() => {
    const seen = new Set<string>();
    const duplicates = new Set<string>();

    for (const option of options.value) {
        if (seen.has(option.value)) {
            duplicates.add(option.value);
        }

        seen.add(option.value);
    }

    return duplicates;
});
</script>

<template>
    <div :id="id" class="grid gap-3">
        <p v-if="unlisted" class="text-sm text-destructive">
            The choices of this field came from a model or a module, which is no
            longer possible. Add them here. Entries keep what they hold.
        </p>
        <p v-if="options.length === 0" class="text-sm text-muted-foreground">
            No choices yet.
        </p>
        <ul v-else ref="listEl" class="grid gap-2">
            <li
                v-for="(option, index) in options"
                :key="index"
                class="grid gap-1 rounded-md border p-2"
            >
                <div class="flex items-center gap-1">
                    <Input
                        class="h-8"
                        :model-value="option.label"
                        placeholder="Shown to editors"
                        :aria-label="`Choice ${index + 1} label`"
                        @update:model-value="setLabel(index, String($event))"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        class="size-7 shrink-0"
                        :disabled="index === 0"
                        :aria-label="`Move choice ${index + 1} up`"
                        @click="moveOption(index, -1)"
                    >
                        <ArrowUp />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        class="size-7 shrink-0"
                        :disabled="index === options.length - 1"
                        :aria-label="`Move choice ${index + 1} down`"
                        @click="moveOption(index, 1)"
                    >
                        <ArrowDown />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        class="size-7 shrink-0"
                        :aria-label="`Remove choice ${index + 1}`"
                        @click="removeOption(index)"
                    >
                        <X />
                    </Button>
                </div>
                <div class="flex items-center gap-2 pl-1">
                    <span class="text-xs text-muted-foreground">Stored as</span>
                    <Input
                        class="h-7 font-mono text-xs"
                        :model-value="option.value"
                        :aria-label="`Choice ${index + 1} stored value`"
                        :aria-invalid="
                            option.value === '' ||
                            duplicateValues.has(option.value)
                                ? true
                                : undefined
                        "
                        @update:model-value="setValue(index, String($event))"
                    />
                </div>
            </li>
        </ul>
        <p v-if="duplicateValues.size > 0" class="text-sm text-destructive">
            Two choices are stored the same way. Give each one its own stored
            value.
        </p>
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="justify-self-start"
            @click="addOption"
        >
            <Plus /> Add a choice
        </Button>
    </div>
</template>
