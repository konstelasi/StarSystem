<script setup lang="ts">
import { closeHistory } from '@tiptap/pm/history';
import { Editor, EditorContent } from '@tiptap/vue-3';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
    watchEffect,
} from 'vue';
import { extensions } from '@/fields/editors/richText/extensions';
import { checkHtml, toHtml } from '@/fields/editors/richText/html';
import type { CheckedHtml } from '@/fields/editors/richText/html';
import {
    cleanPastedHtml,
    hasLocalPicture,
} from '@/fields/editors/richText/paste';
import RichTextToolbar from '@/fields/editors/richText/RichTextToolbar.vue';

const props = defineProps<{
    id: string;
    /** The stored HTML that `checked` was made from. */
    html: string;
    checked: CheckedHtml;
    disabled?: boolean;
    invalid?: boolean;
    describedBy?: string;
    labelledBy?: string;
}>();
const emit = defineEmits<{ change: [html: string]; source: [] }>();

const toolbar = useTemplateRef<InstanceType<typeof RichTextToolbar>>('toolbar');
const pictureNotice = ref(false);

/**
 * What the editor writes for a text, and the HTML that text came from. While
 * the content is back at one of these, the field holds the original again.
 */
const originals = new Map([[props.checked.output, props.html]]);
let sent = props.html;

/** Tab belongs to lists and tables here, so Escape gives it back once. */
let tabLeaves = false;

const attributes = computed(() => {
    const all: Record<string, string | undefined> = {
        id: props.id,
        class: 'rich-text min-h-40 px-3 py-2 outline-none',
        role: 'textbox',
        tabindex: '0',
        'aria-multiline': 'true',
        'aria-labelledby': props.labelledBy,
        'aria-describedby': [
            props.describedBy,
            props.disabled ? undefined : `${props.id}-keys`,
        ]
            .filter(Boolean)
            .join(' '),
        'aria-invalid': props.invalid ? 'true' : undefined,
        'aria-disabled': props.disabled ? 'true' : undefined,
    };

    return Object.fromEntries(
        Object.entries(all).filter(
            (entry): entry is [string, string] => !!entry[1],
        ),
    );
});

const editor = new Editor({
    extensions,
    content: props.checked.content,
    editable: !props.disabled,
    onUpdate: ({ editor: current }) => {
        const output = toHtml(current.state.doc);
        const html = originals.get(output) ?? output;

        if (html !== sent) {
            sent = html;
            emit('change', html);
        }
    },
    editorProps: {
        attributes: () => attributes.value,
        transformPastedHTML: cleanPastedHtml,
        handlePaste: (_view, event) => noticePictures(event.clipboardData),
        handleDrop: (_view, event, _slice, moved) => {
            const refused = !moved && noticePictures(event.dataTransfer);

            if (refused) {
                event.preventDefault();
            }

            return refused;
        },
        handleDOMEvents: { keydown: (_view, event) => leaveOrShortcut(event) },
    },
});

/** True when there is only a picture file, which can't be put in the text. */
function noticePictures(data: DataTransfer | null): boolean {
    const html = data?.getData('text/html') ?? '';
    const files = data?.files.length ?? 0;

    pictureNotice.value = html === '' ? files > 0 : hasLocalPicture(html);

    return html === '' && files > 0 && data?.getData('text/plain') === '';
}

/** Returning true keeps the editor's own handling away from the key. */
function leaveOrShortcut(event: KeyboardEvent): boolean {
    if (event.key === 'Tab' && tabLeaves) {
        tabLeaves = false;

        return true;
    }

    if (!['Shift', 'Control', 'Alt', 'Meta'].includes(event.key)) {
        tabLeaves = event.key === 'Escape';
    }

    if (event.altKey && event.key === 'F10') {
        event.preventDefault();
        toolbar.value?.focus();

        return true;
    }

    if (
        (event.ctrlKey || event.metaKey) &&
        !event.shiftKey &&
        !event.altKey &&
        event.key.toLowerCase() === 'k'
    ) {
        event.preventDefault();
        toolbar.value?.openLink();

        return true;
    }

    return false;
}

watchEffect(() => editor.setEditable(!props.disabled, false));

// The attributes are read again only when the view is refreshed.
watch(attributes, () => editor.view.setProps({}));

/** A label can't point at an editor by itself, so a click on it is passed on. */
const label = () =>
    props.labelledBy ? document.getElementById(props.labelledBy) : null;
const focus = () => editor.commands.focus();

onMounted(() => label()?.addEventListener('click', focus));

onBeforeUnmount(() => {
    label()?.removeEventListener('click', focus);
    editor.destroy();
});

/** Puts another text in as one change that undo takes back. */
function replace(html: string): boolean {
    const next = checkHtml(html);

    if (!next.same || props.disabled) {
        return false;
    }

    originals.set(next.output, html);

    return editor
        .chain()
        .command(({ tr }) => {
            closeHistory(tr);

            return true;
        })
        .setContent(next.content)
        .run();
}

defineExpose({ focus, replace });
</script>

<template>
    <div>
        <RichTextToolbar
            v-if="!disabled"
            ref="toolbar"
            :editor="editor"
            :controls="id"
            @source="emit('source')"
        />
        <p
            v-if="pictureNotice"
            class="border-b px-3 py-2 text-sm text-muted-foreground"
            role="status"
        >
            A picture from your computer can't be put in the text this way.
            Upload it with the picture button in the toolbar.
        </p>
        <EditorContent
            :editor="editor"
            class="max-h-[70vh] overflow-y-auto text-base md:text-sm"
            :class="{ 'cursor-not-allowed opacity-50': disabled }"
        />
        <p v-if="!disabled" :id="`${id}-keys`" class="sr-only">
            Press Alt and F10 for the toolbar. Press Escape and then Tab to
            leave the text.
        </p>
    </div>
</template>
