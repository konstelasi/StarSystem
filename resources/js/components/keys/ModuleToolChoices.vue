<script setup lang="ts">
import { computed } from 'vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import type { KeyTool } from '@/types/keys';

const props = withDefaults(
    defineProps<{ tools: KeyTool[]; heading?: 'h2' | 'h3' }>(),
    { heading: 'h2' },
);

/** The mark of each ticked tool, by name, so what is saved is what was read. */
const ticked = defineModel<Record<string, string>>({ required: true });

const modules = computed(() =>
    [...new Set(props.tools.map((tool) => tool.module))].map((name) => ({
        name,
        tools: props.tools.filter((tool) => tool.module === name),
    })),
);

function toggle(tool: KeyTool, on: boolean) {
    const next = { ...ticked.value };

    if (on) {
        next[tool.name] = tool.mark;
    } else {
        delete next[tool.name];
    }

    ticked.value = next;
}

// StarSystem's words, not the module's, about what a tick lets happen.
function does(tool: KeyTool) {
    return {
        reads: 'Only reads.',
        changes: `Changes something in ${tool.module}, without a person looking first.`,
        publishes:
            'Changes what visitors see, without a person looking first. It works only if the key may also publish on at least one model.',
    }[tool.does];
}
</script>

<template>
    <section v-if="tools.length > 0" class="grid gap-4">
        <div class="space-y-1">
            <component
                :is="heading"
                :class="heading === 'h2' ? 'text-base' : 'text-sm font-medium'"
            >
                Tools from modules
            </component>
            <p class="max-w-prose text-sm text-muted-foreground">
                An AI app can use these when you tick them. What a tool answers
                goes to the company that runs the app.
            </p>
        </div>

        <fieldset v-for="group in modules" :key="group.name" class="grid gap-3">
            <legend class="mb-2 text-sm font-medium">{{ group.name }}</legend>
            <Label
                v-for="tool in group.tools"
                :key="tool.name"
                class="flex max-w-prose items-start gap-3 font-normal"
            >
                <Checkbox
                    :model-value="ticked[tool.name] !== undefined"
                    :disabled="!tool.held"
                    @update:model-value="(on) => toggle(tool, on === true)"
                />
                <span class="grid gap-1">
                    {{ tool.title }}
                    <span class="text-muted-foreground">
                        {{ tool.description }}
                    </span>
                    <span>{{ does(tool) }}</span>
                    <span
                        v-if="tool.changed && ticked[tool.name] === undefined"
                        class="text-warning"
                    >
                        The module changed this tool since it was allowed. Read
                        it again before you tick it.
                    </span>
                    <span v-if="!tool.held" class="text-muted-foreground">
                        You need the permission {{ tool.needs }} to give this.
                    </span>
                </span>
            </Label>
        </fieldset>
    </section>
</template>
