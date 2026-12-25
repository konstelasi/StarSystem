// @vitest-environment page
import type { Editor } from '@tiptap/core';
import { afterEach, expect, test, vi } from 'vite-plus/test';
import { createApp, h, nextTick, ref } from 'vue';
import { loadRichText } from '@/fields/editors/richText/load';
import RichTextEditor from '@/fields/editors/RichTextEditor.vue';

vi.mock('@/composables/useAbilities', () => ({
    useAbilities: () => ({ can: () => true }),
}));
vi.mock('@/components/files/FilePicker.vue', async () => {
    const { h: create } = await import('vue');

    // Stands in for the dialog, with one file to choose.
    return {
        default: {
            emits: ['select', 'update:open'],
            setup:
                (
                    _: unknown,
                    {
                        emit,
                    }: { emit: (name: string, ...rest: unknown[]) => void },
                ) =>
                () =>
                    create(
                        'button',
                        {
                            onClick: () =>
                                emit(
                                    'select',
                                    ['1'],
                                    [
                                        {
                                            uuid: '1',
                                            url: 'https://old.test/files/1/roti%20sobek.jpg',
                                            alt: 'Bread',
                                        },
                                    ],
                                ),
                        },
                        'Pick the file',
                    ),
        },
    };
});

await loadRichText();

let close = () => {};
afterEach(() => close());

async function open(stored: string, disabled = false) {
    const value = ref(stored);
    const sent: string[] = [];
    const field = ref<InstanceType<typeof RichTextEditor>>();
    const page = document.createElement('div');
    document.body.append(page);

    const app = createApp({
        render: () =>
            h(RichTextEditor, {
                ref: field,
                id: 'field-1',
                modelValue: value.value,
                disabled,
                'onUpdate:modelValue': (html: string) => {
                    sent.push(html);
                    value.value = html;
                },
            }),
    });
    app.mount(page);
    close = () => {
        app.unmount();
        page.remove();
    };

    const settle = async () => {
        for (let i = 0; i < 6; i++) {
            await nextTick();
        }
    };
    await settle();

    return {
        value,
        sent,
        page,
        settle,
        field: () => field.value!,
        source: () => page.querySelector('textarea'),
        editor: () =>
            (
                page.querySelector('.ProseMirror') as unknown as {
                    editor: Editor;
                }
            ).editor,
        press: async (label: string) => {
            const button = [...page.querySelectorAll('button')].find((item) =>
                (item.getAttribute('aria-label') ?? item.textContent)?.includes(
                    label,
                ),
            );
            expect(button, label).toBeDefined();
            button!.click();
            await settle();
        },
    };
}

test('opening a text and looking at its source changes nothing', async () => {
    // Ends in a table, after which the editor adds a line to type on.
    const stored =
        '<p><b>Hi</b></p>\n<table><tr><th>H</th></tr><tr><td>a</td></tr></table>';
    const page = await open(stored);

    expect(page.source()).toBeNull();
    page.editor().commands.focus();
    await page.press('HTML source');
    expect(page.source()?.value).toBe(stored);
    await page.press('Show formatted text');
    expect(page.source()).toBeNull();
    expect(page.sent).toEqual([]);
});

test('undoing every change gives the stored text again', async () => {
    const page = await open('<p><b>Hi</b></p>\n');

    page.editor().commands.insertContentAt(3, ' there');
    expect(page.value.value).toBe('<p><strong>Hi there</strong></p>');
    page.editor().commands.undo();
    expect(page.value.value).toBe('<p><b>Hi</b></p>\n');
});

test('an emptied text is sent as nothing', async () => {
    const page = await open('<p>Hi</p>');

    page.editor().commands.clearContent();
    expect(page.value.value).toBe('');
});

test('a text the editor cannot hold opens as source and says why', async () => {
    const stored = '<p>a</p><!--more--><p>b</p>';
    const page = await open(stored);

    expect(page.source()?.value).toBe(stored);
    expect(page.page.textContent).toContain('it loses hidden comments');

    await page.press('Show formatted text anyway');
    expect(page.source()).toBeNull();
    expect(page.sent).toEqual([]);

    page.editor().commands.insertContentAt(2, '!');
    expect(page.value.value).toBe('<p>a!</p><p>b</p>');
});

test('source that was typed is kept and checked again', async () => {
    const page = await open('<p>a</p>');
    await page.press('HTML source');

    const source = page.source()!;
    source.value = '<p class="x">a</p>';
    source.dispatchEvent(new Event('input'));
    await page.settle();
    expect(page.value.value).toBe('<p class="x">a</p>');

    await page.press('Show formatted text');
    expect(page.source()?.value).toBe('<p class="x">a</p>');
    expect(page.page.textContent).toContain('it loses style classes');
});

test('a text from outside replaces what is shown', async () => {
    const page = await open('<p>a</p>');

    page.value.value = '<p>b</p>';
    await page.settle();
    expect(page.editor().getText()).toContain('b');
    expect(page.sent).toEqual([]);
});

test('a suggestion goes through the editor, so undo takes it back', async () => {
    const page = await open('<p><i>a</i></p>');

    page.field().replace('<h2>New</h2>\n<ul><li>x</li></ul>');
    expect(page.value.value).toBe('<h2>New</h2>\n<ul><li>x</li></ul>');
    page.editor().commands.undo();
    expect(page.value.value).toBe('<p><i>a</i></p>');
});

test('a suggestion the editor cannot hold is shown as source', async () => {
    const page = await open('<p>a</p>');

    page.field().replace('<div>b</div>');
    await page.settle();
    expect(page.value.value).toBe('<div>b</div>');
    expect(page.source()?.value).toBe('<div>b</div>');
});

test('a field that is switched off has no toolbar', async () => {
    const page = await open('<p>a</p>', true);

    expect(page.page.querySelector('[role=toolbar]')).toBeNull();
    expect(
        page.page.querySelector('#field-1')?.getAttribute('contenteditable'),
    ).toBe('false');
});

test('"## " at the start of a line makes a heading', async () => {
    const page = await open('');
    const { view } = page.editor();

    page.editor().commands.insertContent('##');
    view.someProp('handleTextInput', (handle) =>
        handle(view, 3, 3, ' ', () => view.state.tr.insertText(' ')),
    );
    page.editor().commands.insertContent('Title');
    expect(page.value.value).toBe('<h2>Title</h2>');
});

test('the buttons format the text', async () => {
    const page = await open('<p>a</p>');

    page.editor().commands.selectAll();
    await page.press('Bold');
    await page.press('Bullet list');
    expect(page.value.value).toBe('<ul><li><strong>a</strong></li></ul>');

    // The toolbar follows the text two frames later.
    const undo =
        page.page.querySelector<HTMLButtonElement>('[aria-label=Undo]')!;
    await vi.waitFor(() => expect(undo.disabled).toBe(false));
    undo.click();
    page.editor().commands.undo();
    expect(page.value.value).toBe('<p>a</p>');
});

test('a link gets the address that was meant', async () => {
    const page = await open('<p>a</p>');
    const type = async (id: string, text: string) => {
        const input = page.page.querySelector<HTMLInputElement>(
            `input[id$=${id}]`,
        )!;
        input.value = text;
        input.dispatchEvent(new Event('input'));
        await page.settle();
    };

    page.editor().commands.selectAll();
    await page.press('Link');
    await type('address', 'javascript:x()');
    await page.press('Add link');
    expect(page.page.querySelector('[role=alert]')).not.toBeNull();
    expect(page.sent).toEqual([]);

    await type('address', 'example.com');
    await page.press('Add link');
    expect(page.value.value).toBe('<p><a href="https://example.com">a</a></p>');
});

test('a picture brings its alternative text, which can be changed', async () => {
    const page = await open('');

    await page.press('Pick the file');
    expect(page.value.value).toBe(
        '<p><img src="/files/1/roti%20sobek.jpg" alt="Bread"></p>',
    );

    // The toolbar follows the selection two frames later.
    await vi.waitFor(() =>
        expect(page.page.querySelector('input[id$=alt]')).not.toBeNull(),
    );
    const alt = page.page.querySelector<HTMLInputElement>('input[id$=alt]')!;
    expect(alt.value).toBe('Bread');
    alt.value = 'Torn bread';
    alt.dispatchEvent(new Event('input'));
    alt.dispatchEvent(new Event('change'));
    expect(page.value.value).toContain('alt="Torn bread"');

    await page.press('Remove picture');
    expect(page.value.value).toBe('');
});

test('a table is added and grows', async () => {
    const page = await open('');

    page.editor().commands.insertTable({
        rows: 2,
        cols: 1,
        withHeaderRow: true,
    });
    page.editor().commands.addRowAfter();
    expect(page.value.value).toBe(
        '<table><thead><tr><th></th></tr></thead><tbody><tr><td></td></tr><tr><td></td></tr></tbody></table>',
    );
});
