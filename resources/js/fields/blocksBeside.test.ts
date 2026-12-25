// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import {
    computed,
    createApp,
    defineComponent,
    h,
    nextTick,
    ref,
    shallowRef,
} from 'vue';
import EntryForm from '@/components/entries/EntryForm.vue';
import { provideEntryForm } from '@/components/entries/entryFormContext';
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

test('a message stays with its block and takes the cursor once', async () => {
    Element.prototype.scrollIntoView = () => {};
    const root = document.createElement('div');
    document.body.append(root);
    const picture = (id: string) => ({
        id,
        type: 'picture',
        data: { caption: '' },
    });
    const value = shallowRef([picture('aaaa1111'), picture('bbbb2222')]);
    const shown = ref(true);
    const Field = defineComponent({
        setup: () => () =>
            shown.value
                ? h(BlocksField, { field, modelValue: value.value })
                : h('input', { id: 'elsewhere' }),
    });
    const inside = { 'bbbb2222.data.caption': 'Caption is too long.' };
    const app = createApp(
        defineComponent({
            setup() {
                provideEntryForm({
                    links: computed(() => ({})),
                    files: computed(() => ({})),
                    errorsInside: ref({ content: inside }),
                    firstError: computed(() => 'content'),
                });

                return () => h(Field);
            },
        }),
    );
    app.mount(root);

    const focused = () => document.activeElement?.id;
    await vi.waitFor(() =>
        expect(focused()).toBe('field-content-bbbb2222-caption'),
    );

    // As when another tab is opened, the list changes and the tab reopens.
    shown.value = false;
    await nextTick();
    value.value = [picture('cccc3333'), ...value.value];
    root.querySelector<HTMLElement>('#elsewhere')!.focus();
    shown.value = true;
    await nextTick();
    await nextTick();
    await new Promise((resolve) => setTimeout(resolve, 100));

    const rows = [...root.querySelectorAll('[data-block-id]')];
    expect(rows.map((row) => row.textContent?.includes('too long'))).toEqual([
        false,
        false,
        true,
    ]);
    expect(focused()).not.toBe('field-content-bbbb2222-caption');

    app.unmount();
    root.remove();
});

test('buttons of blocks with the same label say which block', () => {
    const root = document.createElement('div');
    const value = [
        { id: 'aaaa1111', type: 'picture', data: {} },
        { id: 'bbbb2222', type: 'quote', data: {} },
        { id: 'cccc3333', type: 'picture', data: {} },
    ];
    const app = createApp({
        render: () => h(BlocksField, { field, modelValue: value }),
    });
    app.mount(root);

    expect(
        [...root.querySelectorAll('[data-part="up"]')].map((button) =>
            button.getAttribute('aria-label'),
        ),
    ).toEqual([
        'Move Picture, block 1, up',
        'Move quote up',
        'Move Picture, block 3, up',
    ]);
    expect(root.textContent).toContain("This kind of block isn't available");

    app.unmount();
});

test('a hidden block says so on its row and above its fields', async () => {
    const root = document.createElement('div');
    document.body.append(root);
    const blocks = [
        {
            id: 'aaaa1111',
            type: 'picture',
            data: { caption: '' },
            hidden: true,
        },
        { id: 'bbbb2222', type: 'picture', data: { caption: '' } },
    ];
    const app = createApp({
        render: () => h(BlocksField, { field, modelValue: blocks }),
    });
    app.mount(root);

    const rows = [...root.querySelectorAll('[data-block-id]')];
    const sentence = "Visitors don't see this block.";
    expect(rows.map((row) => row.textContent?.includes('Hidden'))).toEqual([
        true,
        false,
    ]);

    for (const head of root.querySelectorAll<HTMLElement>(
        '[data-part="toggle"]',
    )) {
        head.click();
    }

    await nextTick();

    expect(rows.map((row) => row.textContent?.includes(sentence))).toEqual([
        true,
        false,
    ]);
    // Its fields can still be edited.
    expect(rows[0].querySelector('input')?.disabled).toBe(false);

    app.unmount();
    root.remove();
});
