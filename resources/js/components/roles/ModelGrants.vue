<script setup lang="ts">
import { ChevronRight } from '@lucide/vue';
import AbilityChoice from '@/components/roles/AbilityChoice.vue';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import type { ModelAbilityRow, ModelChoice, RoleAbility } from '@/types/roles';

/**
 * What a role or an API key may do on particular models, one folding row per
 * model. For a role the choices add to its areas and never take anything away.
 */
const props = withDefaults(
    defineProps<{
        models: ModelChoice[];
        rows: ModelAbilityRow[];
        /** The abilities given, by model id. A model with none is left out. */
        modelValue: Record<number, string[]>;
        disabled: boolean;
        /** What a model with nothing ticked says. */
        empty?: string;
        /** What one and several of the choices are called. */
        unit?: [string, string];
    }>(),
    { empty: 'Nothing extra', unit: () => ['permission', 'permissions'] },
);

const emit = defineEmits<{
    'update:modelValue': [value: Record<number, string[]>];
}>();

const selectedFor = (id: number) => props.modelValue[id] ?? [];

const usable = (row: ModelAbilityRow, selected: string[]) =>
    !row.needs || row.needs.some((key) => selected.includes(key));

function change(id: number, ticked: string[]) {
    const next = { ...props.modelValue };
    const selected = ticked.filter((key) =>
        props.rows.every((row) => row.key !== key || usable(row, ticked)),
    );

    if (selected.length === 0) {
        delete next[id];
    } else {
        next[id] = selected;
    }

    emit('update:modelValue', next);
}

/** The rows as the areas have them, with what the person editing may give for this model. */
const rowsFor = (model: ModelChoice): RoleAbility[] =>
    props.rows.map((row) => ({
        key: row.key,
        label: row.label,
        held:
            model.held.includes(row.key) && usable(row, selectedFor(model.id)),
        choices: row.choices,
        hint: row.hint,
        own: row.own
            ? { ...row.own, held: model.held.includes(row.own.key) }
            : undefined,
    }));

function summary(id: number): string {
    const count = selectedFor(id).length;

    if (count === 0) {
        return props.empty;
    }

    return `${count} ${props.unit[count === 1 ? 0 : 1]}`;
}
</script>

<template>
    <div class="grid gap-2">
        <Collapsible
            v-for="model in models"
            :key="model.id"
            :default-open="selectedFor(model.id).length > 0"
            class="rounded-md border"
        >
            <CollapsibleTrigger
                class="group flex w-full items-center gap-2 px-3 py-2 text-left text-sm"
            >
                <ChevronRight
                    class="size-4 shrink-0 transition-transform group-data-[state=open]:rotate-90"
                />
                <span class="font-medium">{{ model.label }}</span>
                <span v-if="model.group" class="text-muted-foreground">
                    {{ model.group }}
                </span>
                <span
                    class="ml-auto tabular-nums"
                    :class="{
                        'text-muted-foreground':
                            selectedFor(model.id).length === 0,
                    }"
                >
                    {{ summary(model.id) }}
                </span>
            </CollapsibleTrigger>
            <CollapsibleContent>
                <div class="grid gap-3 border-t px-3 py-3">
                    <AbilityChoice
                        v-for="ability in rowsFor(model)"
                        :key="ability.key"
                        :ability="ability"
                        :selected="selectedFor(model.id)"
                        :disabled="disabled"
                        @update:selected="(next) => change(model.id, next)"
                    />
                </div>
            </CollapsibleContent>
        </Collapsible>
    </div>
</template>
