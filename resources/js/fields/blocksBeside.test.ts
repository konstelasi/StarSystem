// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { createApp, h } from 'vue';
import BlocksField from '@/fields/blocks.vue';
import type { BlockTypeJson, FieldSpecJson } from '@/types/schema';

const type: BlockTypeJson = {
    key: 'picture',
    label: 'Picture',
    description: 'One picture with a line of text under it.',
    icon: 'image',
    fields: [
        {
            key: 'caption',
            label: 'Caption',
            type: 'text',
            helper: null,
            required: false,
            settings: {},
            link_text: null,
        },
    ],
};

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { blockTypes: [type] } }),
}));

const field = {
    uuid: 'content',
    key: 'content',
    label: 'Content',
    type: 'blocks',
    settings: {},
} as unknown as FieldSpecJson;

test('a block clicked in the page opens and its first input gets the focus', async () => {
    Element.prototype.scrollIntoView = () => {};
    const root = document.createElement('div');
    document.body.append(root);
    const app = createApp({
        render: () =>
            h(BlocksField, {
                field,
                modelValue: [
                    { id: 'k3f9a2c1', type: 'picture', data: { caption: '' } },
                ],
            }),
    });
    app.mount(root);

    const open = (id: string) =>
        window.dispatchEvent(
            new window.CustomEvent('starsystem:open-block', {
                detail: { id },
            }),
        );

    open('elsewhere');
    expect(root.querySelector('input')).toBeNull();

    open('k3f9a2c1');
    await vi.waitFor(() =>
        expect(document.activeElement?.id).toBe('field-k3f9a2c1-caption'),
    );

    app.unmount();
    root.remove();
});
