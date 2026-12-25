<script setup lang="ts">
import { Button } from '@starsystem/ui';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import { PAGE_WIDTHS, blockRow, fit, holdStill, showBlock } from './beside';
import type { Width } from './beside';

/**
 * The saved page in a frame beside the form. It loads again after a save, at
 * the place it was scrolled to. Going into a block of the form shows that
 * block in the page, and a click on one in the page opens it in the form.
 */
const props = defineProps<{ url: string; version: number; width: Width }>();
const emit = defineEmits<{ width: [value: Width]; hide: [] }>();

const box = useTemplateRef<HTMLElement>('box');
const frame = useTemplateRef<HTMLIFrameElement>('frame');

const size = ref({ width: 0, height: 0 });
const fitted = computed(() => fit(size.value, PAGE_WIDTHS[props.width]));

let kept = 0;
let ready = false;
/** The block last clicked in the page, which is in view already. */
let clicked: string | null = null;

function loaded() {
    ready = true;

    try {
        const view = frame.value?.contentWindow;
        const page = frame.value?.contentDocument;

        if (!view || !page) {
            return;
        }

        holdStill(page, (id) => {
            clicked = id;
            window.focus();
            window.dispatchEvent(
                new CustomEvent('starsystem:open-block', { detail: { id } }),
            );
        });
        view.scrollTo({ top: kept, behavior: 'instant' });
    } catch {
        // A page that can't be reached is only shown.
    }
}

watch([() => props.url, () => props.version], ([url], [before]) => {
    const view = frame.value?.contentWindow;

    // Another entry gets a new frame, from the top.
    if (url !== before || !view) {
        kept = 0;
        ready = false;

        return;
    }

    try {
        // A second save while the page loads keeps the place from before it.
        if (ready) {
            kept = view.scrollY;
        }
    } catch {
        kept = 0;
    }

    ready = false;
    // Not reload(), which would load again whatever the frame strayed to.
    view.location.replace(url);
});

function follow(event: FocusEvent) {
    const row = blockRow(event.target);
    const id = row?.dataset.blockId;

    // Moving between the inputs of one block leaves the page alone.
    if (!id || row === blockRow(event.relatedTarget)) {
        return;
    }

    const scroll = clicked !== id;
    clicked = null;

    try {
        const view = frame.value?.contentWindow;

        if (view && ready) {
            showBlock(view, id, scroll);
        }
    } catch {
        // As above.
    }
}

let observer: ResizeObserver | undefined;

onMounted(() => {
    // The page's column grows to about half while this is open.
    document.documentElement.style.setProperty(
        '--entry-beside',
        'minmax(28rem, 50%)',
    );
    document.addEventListener('focusin', follow);

    observer = new ResizeObserver(([entry]) => {
        const { width, height } = entry.contentRect;
        size.value = { width, height };
    });
    observer.observe(box.value as HTMLElement);
});

onBeforeUnmount(() => {
    document.documentElement.style.removeProperty('--entry-beside');
    document.removeEventListener('focusin', follow);
    observer?.disconnect();
});

const WIDTHS: { value: Width; label: string }[] = [
    { value: 'phone', label: 'Phone' },
    { value: 'computer', label: 'Computer' },
];
</script>

<template>
    <!-- Last in its column, so what follows never slides under it. It stays
         below the admin's header while the form scrolls. -->
    <section
        aria-label="The page beside the form"
        style="
            order: 1;
            position: sticky;
            top: 4.5rem;
            height: calc(100svh - 5.5rem);
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        "
    >
        <div style="display: flex; flex-wrap: wrap; gap: 0.5rem">
            <Button
                v-for="choice in WIDTHS"
                :key="choice.value"
                type="button"
                size="sm"
                :variant="width === choice.value ? 'default' : 'outline'"
                :aria-pressed="width === choice.value"
                :data-width="choice.value"
                @click="emit('width', choice.value)"
            >
                {{ choice.label }}
            </Button>
            <Button
                type="button"
                size="sm"
                variant="ghost"
                style="margin-left: auto"
                @click="emit('hide')"
            >
                Hide
            </Button>
        </div>
        <p style="font-size: 0.875rem; color: var(--muted-foreground)">
            Shows what is saved. Save to see your latest changes.
        </p>
        <div
            ref="box"
            style="
                position: relative;
                flex: 1;
                min-height: 0;
                overflow: hidden;
                border: 1px solid var(--border);
                background: var(--muted);
            "
        >
            <iframe
                :key="url"
                ref="frame"
                title="The saved page"
                :src="url"
                :style="{
                    position: 'absolute',
                    top: 0,
                    left: `${fitted.left}px`,
                    width: `${PAGE_WIDTHS[width]}px`,
                    height: `${fitted.height}px`,
                    transform: `scale(${fitted.scale})`,
                    transformOrigin: '0 0',
                    border: 0,
                    background: '#ffffff',
                }"
                @load="loaded"
            />
        </div>
    </section>
</template>
