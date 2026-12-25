import { shallowRef } from 'vue';

export type RichTextModule = typeof import('@/fields/editors/richText/index');

/** The editor once it has loaded, shared by every rich text field. */
export const richText = shallowRef<RichTextModule | null>(null);

export async function loadRichText(): Promise<RichTextModule> {
    return (richText.value ??= await import('@/fields/editors/richText/index'));
}
