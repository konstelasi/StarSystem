// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { createApp, defineComponent, h, nextTick, ref } from 'vue';
import { provideWritingHelp } from '@/components/ai/writingHelpContext';
import BlocksField from '@/fields/blocks.vue';
import type { Block, BlockTypeJson, FieldSpecJson } from '@/types/schema';

const value = (key: string, label: string, type: string, required = false) => ({
    key,
    label,
    type,
    helper: null,
    required,
    settings: type === 'file' ? { accept: ['image/*'] } : {},
    link_text: null,
});

const picture: BlockTypeJson = {
    key: 'picture',
    label: 'Picture',
    description: 'One picture with a line of text under it.',
    icon: 'image',
    fields: [
        value('picture', 'Picture', 'file', true),
        value('caption', 'Caption', 'text'),
    ],
};

vi.mock('@inertiajs/vue3', () => ({
    Link: {},
    usePage: () => ({ props: { blockTypes: [picture], aiHelp: true } }),
}));

const field = {
    uuid: 'content',
    key: 'content',
    label: 'Content',
    type: 'blocks',
    settings: {},
} as unknown as FieldSpecJson;

const button = (words: string) =>
    [...document.querySelectorAll('button')].find(
        (found) => found.textContent?.trim() === words,
    );

test('suggested blocks are read first, added unsaved and can be taken out', async () => {
    const answer = {
        blocks: [{ type: 'picture', data: { caption: 'Our oven.' } }],
    };
    const fetch = vi.fn<typeof globalThis.fetch>(
        async () => new Response(JSON.stringify(answer)),
    );
    vi.stubGlobal('fetch', fetch);

    const blocks = ref<Block[]>([]);
    const root = document.createElement('div');
    document.body.append(root);
    const app = createApp(
        defineComponent(() => {
            provideWritingHelp(7);

            return () =>
                h(BlocksField, {
                    field,
                    modelValue: blocks.value,
                    'onUpdate:modelValue': (next: Block[]) => {
                        blocks.value = next;
                    },
                });
        }),
    );
    app.mount(root);

    button('Suggest a page')!.click();
    await vi.waitFor(() =>
        expect(document.querySelector('textarea')).not.toBeNull(),
    );

    const textarea = document.querySelector('textarea')!;
    textarea.value = 'A bakery.';
    textarea.dispatchEvent(new window.Event('input'));
    await nextTick();
    button('Suggest')!.click();

    await vi.waitFor(() => expect(button('Add these blocks')).toBeDefined());
    expect(document.body.textContent).toContain('Our oven.');
    expect(JSON.parse(fetch.mock.calls[0][1]!.body as string)).toEqual({
        field: 'content',
        request: 'A bakery.',
    });
    expect(blocks.value).toEqual([]);

    button('Add these blocks')!.click();
    await nextTick();

    expect(blocks.value).toHaveLength(1);
    expect(blocks.value[0].data.caption).toBe('Our oven.');
    expect(root.textContent).toContain('1 block was added.');
    expect(button('Suggest a page')).toBeUndefined();

    root.querySelector<HTMLElement>('[data-part="toggle"]')!.click();
    await nextTick();
    expect(root.textContent).toContain('Choose a picture.');

    button('Undo')!.click();
    await nextTick();

    expect(blocks.value).toEqual([]);
    expect(button('Suggest a page')).toBeDefined();

    app.unmount();
    root.remove();
    vi.unstubAllGlobals();
});
