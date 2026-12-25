/** Loaded only by `load.ts`, so Tiptap stays in a file of its own. */
import '@/fields/editors/richText/richText.css';

export { default as FormattedEditor } from '@/fields/editors/richText/FormattedEditor.vue';
export { default as FormattedText } from '@/fields/editors/richText/FormattedText.vue';
export { checkHtml } from '@/fields/editors/richText/html';
