<script setup lang="ts">
import { Button, InputError } from '@starsystem/ui';
import { computed, nextTick, ref } from 'vue';
import { inOrder, moveLine } from './menuOrder';
import type { MenuLine } from './menuOrder';

const props = defineProps<{
    /** The lines after Home, as visitors get them now. */
    lines: MenuLine[];
    errors: Record<string, string | undefined>;
    disabled: boolean;
}>();

/** The keys in the order chosen here, or empty while it is left as it is. */
const chosen = defineModel<string[]>({ required: true });

const shown = computed(() => inOrder(props.lines, chosen.value));

/** A refused line is reported under its position, such as "menu.0". */
const error = computed(
    () =>
        Object.entries(props.errors).find(
            ([key]) => key === 'menu' || key.startsWith('menu.'),
        )?.[1],
);

const list = ref<HTMLElement | null>(null);
/** Where the line moved last is now, for screen readers. */
const said = ref('');

async function move(line: MenuLine, by: -1 | 1) {
    chosen.value = moveLine(props.lines, chosen.value, line.key, by);
    await nextTick();

    // Home is the first line of the menu, so it is counted too.
    const place = shown.value.findIndex((row) => row.key === line.key) + 2;
    said.value = `${line.label} is now ${place} of ${shown.value.length + 1}.`;

    // Moving the row drops the focus, and a button at an end is off.
    const row = list.value?.querySelector(`[data-line="${line.key}"]`);
    const button = (way: number) =>
        row?.querySelector<HTMLButtonElement>(`[data-by="${way}"]`);
    const used = button(by);
    (used?.disabled ? button(-by) : used)?.focus();
}
</script>

<template>
    <section
        v-if="lines.length >= 2"
        class="frontend-section"
        data-test="site-menu"
    >
        <h2 class="frontend-heading">Order of the menu</h2>

        <ol ref="list" class="frontend-menu">
            <li class="frontend-menu-line">Home</li>
            <li
                v-for="(line, position) in shown"
                :key="line.key"
                class="frontend-menu-line"
                :data-line="line.key"
            >
                <span class="frontend-menu-name">{{ line.label }}</span>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-by="-1"
                    :aria-label="`Move ${line.label} up`"
                    :disabled="disabled || position === 0"
                    @click="move(line, -1)"
                >
                    Up
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-by="1"
                    :aria-label="`Move ${line.label} down`"
                    :disabled="disabled || position === shown.length - 1"
                    @click="move(line, 1)"
                >
                    Down
                </Button>
            </li>
        </ol>

        <p class="frontend-note">
            A page comes into the menu with the box on the page itself. A new
            one is added after the pages already there.
        </p>
        <p class="frontend-spoken" aria-live="polite">{{ said }}</p>
        <InputError :message="error" />
    </section>
</template>
