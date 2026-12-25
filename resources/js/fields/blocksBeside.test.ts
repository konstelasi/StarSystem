// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { createApp, h, nextTick } from 'vue';
import EntryForm from '@/components/entries/EntryForm.vue';
import BlocksField from '@/fields/blocks.vue';
import type {
    BlockTypeJson,
    FieldSpecJson,
    ModelSchemaJson,
} from '@/types/schema';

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
    Link: {},
    usePage: () => ({ props: { blockTypes: [type] } }),
}));

const field = {
    uuid: 'content',
    key: 'content',
    label: 'Content',
    type: 'blocks',
    settings: {},
} as unknown as FieldSpecJson;

test('a block clicked in the page opens its tab and its first input', async () => {
    Element.prototype.scrollIntoView = () => {};
    const root = document.createElement('div');
    document.body.append(root);
    const blocks = [{ id: 'k3f9a2c1', type: 'picture', data: { caption: '' } }];
    const inTab = (key: string, slot: string, kind: string) => ({
        ...field,
        uuid: key,
        key,
        label: key,
        type: kind,
        layout_slot: slot,
    });
    const schema = {
        layout: [
            {
                id: 'tabs',
                kind: 'tabs',
                slots: [{ id: 'first' }, { id: 'second' }],
            },
        ],
        fields: [
            inTab('title', 'first', 'text'),
            inTab('content', 'second', 'blocks'),
            // Holds the same id, and only the first of the two answers.
            inTab('footer', 'second', 'blocks'),
        ],
    } as unknown as ModelSchemaJson;
    const app = createApp({
        render: () =>
            h(EntryForm, {
                schema,
                values: { title: '', content: blocks, footer: blocks },
                errors: {},
            }),
    });
    app.mount(root);

    const open = (id: string) =>
        window.dispatchEvent(
            new window.CustomEvent('starsystem:open-block', {
                detail: { id },
            }),
        );
    const inputs = () =>
        [...root.querySelectorAll('input')].map((input) => input.id);

    open('elsewhere');
    await nextTick();
    expect(inputs()).toEqual(['field-title']);

    open('k3f9a2c1');
    await vi.waitFor(() =>
        expect(document.activeElement?.id).toBe(
            'field-content-k3f9a2c1-caption',
        ),
    );
    expect(inputs()).toEqual(['field-content-k3f9a2c1-caption']);

    app.unmount();
    root.remove();
});

test('two fields with the same block id give the page no id twice', async () => {
    const root = document.createElement('div');
    document.body.append(root);
    const value = [{ id: 'imported', type: 'picture', data: { caption: '' } }];
    const app = createApp({
        render: () =>
            ['body', 'footnote'].map((key) =>
                h(BlocksField, {
                    field: { ...field, uuid: key, key },
                    modelValue: value,
                }),
            ),
    });
    app.mount(root);

    for (const head of root.querySelectorAll<HTMLElement>(
        '[data-part="toggle"]',
    )) {
        head.click();
    }

    await nextTick();

    const ids = [...root.querySelectorAll('[id]')].map((found) => found.id);
    expect(root.querySelectorAll('input')).toHaveLength(2);
    expect(new Set(ids).size).toBe(ids.length);

    app.unmount();
    root.remove();
});
