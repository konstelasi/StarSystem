<script setup lang="ts">
import { nextTick, onMounted, useTemplateRef, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { loadRichText, richText } from '@/fields/editors/richText/load';
import { useRichTextView } from '@/fields/editors/richText/useRichTextView';

/**
 * Formatted text with a toolbar, or its HTML source when the formatted view
 * can't hold all of it. The value is an HTML string, and it is the loaded
 * one, letter for letter, until the person changes something.
 */
const props = defineProps<{
    id: string;
    modelValue: string;
    disabled?: boolean;
    invalid?: boolean;
    describedBy?: string;
    labelledBy?: string;
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const { failed, view, checked, lost, opened, loading, ...text } =
    useRichTextView();

const root = useTemplateRef<HTMLElement>('root');
const editor =
    useTemplateRef<
        InstanceType<NonNullable<typeof richText.value>['FormattedEditor']>
    >('editor');

/** The value as this field last sent or received it. */
let known = props.modelValue;

function send(value: string) {
    known = value;
    emit('update:modelValue', value);
}

onMounted(async () => {
    try {
        const { checkHtml } = richText.value ?? (await loadRichText());
        const hadFocus = root.value?.contains(document.activeElement);

        text.start(checkHtml, props.modelValue);

        if (hadFocus) {
            await focus();
        }
    } catch {
        failed.value = true;
    }
});

watch(
    () => props.modelValue,
    (value) => {
        if (value !== known) {
            known = value;
            text.open(value);
        }
    },
);

async function focus() {
    await nextTick();

    if (view.value === 'formatted') {
        editor.value?.focus();
    } else {
        document.getElementById(props.id)?.focus();
    }
}

function showSource() {
    text.showSource();
    void focus();
}

function showFormatted() {
    text.open(props.modelValue);
    void focus();
}

function showAnyway() {
    text.showAnyway(props.modelValue);
    void focus();
}

function typeSource(event: Event) {
    lost.value = [];
    send((event.target as HTMLTextAreaElement).value);
}

/** Puts another text in the field. In the formatted view undo takes it back. */
function replace(html: string) {
    if (view.value === 'formatted' && editor.value?.replace(html)) {
        return;
    }

    send(html);

    if (view.value === 'formatted') {
        text.open(html);
    } else {
        lost.value = [];
    }
}

defineExpose({ replace });
</script>

<template>
    <div
        ref="root"
        class="overflow-hidden rounded-md border border-input shadow-xs transition-[color,box-shadow] focus-within:border-ring focus-within:ring-3 focus-within:ring-ring/50 has-[[aria-invalid=true]]:border-destructive dark:bg-input/30"
    >
        <div
            v-if="loading"
            :id="id"
            tabindex="-1"
            class="flex min-h-40 items-center justify-center gap-2 text-sm text-muted-foreground outline-none"
        >
            <Spinner /> Loading the text editor
        </div>

        <component
            :is="richText.FormattedEditor"
            v-else-if="view === 'formatted' && richText && checked"
            :id="id"
            ref="editor"
            :key="opened"
            :html="modelValue"
            :checked="checked"
            :disabled="disabled"
            :invalid="invalid"
            :described-by="describedBy"
            :labelled-by="labelledBy"
            @change="send"
            @source="showSource"
        />

        <template v-else>
            <div
                class="flex min-h-10 flex-wrap items-center justify-between gap-2 border-b bg-muted/50 px-3 py-1 text-xs text-muted-foreground"
            >
                <span>HTML source</span>
                <Button
                    v-if="!failed && lost.length === 0"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="showFormatted"
                >
                    Show formatted text
                </Button>
            </div>
            <div
                v-if="failed || lost.length > 0"
                class="grid justify-items-start gap-2 border-b px-3 py-2 text-sm"
                role="status"
            >
                <p v-if="failed">
                    The text editor didn't load, so this is the HTML source. You
                    can change it here, or reload the page to try again.
                </p>
                <template v-else>
                    <p>
                        This text is shown as HTML source because the formatted
                        view can't hold all of it. If you switch and then change
                        something, it loses {{ lost.join(', ') }}.
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="showAnyway"
                    >
                        Show formatted text anyway
                    </Button>
                </template>
            </div>
            <textarea
                :id="id"
                class="block min-h-40 w-full resize-y bg-transparent px-3 py-2 font-mono text-base leading-relaxed outline-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm"
                spellcheck="false"
                :value="modelValue"
                :disabled="disabled"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
                @input="typeSource"
            />
        </template>
    </div>
</template>
