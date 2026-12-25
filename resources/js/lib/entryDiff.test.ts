import { expect, test } from 'vite-plus/test';
import { entryChanges, sameValue } from '@/lib/entryDiff';
import type { EntryNames } from '@/lib/entryDiff';
import type { BlockTypeJson, FieldSpecJson } from '@/types/schema';

const field = (
    key: string,
    type: string,
    settings: Record<string, unknown> = {},
) =>
    ({
        uuid: key,
        key,
        label: key,
        type,
        required: false,
        filterable: false,
        shown_in_list: false,
        layout_slot: null,
        settings,
    }) as FieldSpecJson;

const names: EntryNames = {
    files: { 'aa-1': 'cover.jpg' },
    links: { author: { '12': { label: 'Rina Santoso', state: 'ok' } } },
};

test('only the fields that differ are listed', () => {
    const fields = [field('title', 'text'), field('price', 'number')];

    expect(
        entryChanges(
            fields,
            { title: 'Hello', price: 5 },
            { title: 'Hello', price: 7 },
            names,
        ),
    ).toEqual([{ field: fields[1], kind: 'value', before: '5', after: '7' }]);
});

test('files and linked entries are named', () => {
    const changes = entryChanges(
        [
            field('cover', 'file'),
            field('author', 'relation', { multiple: true }),
        ],
        { cover: 'aa-1', author: [12, 13] },
        { author: [13, 14] },
        names,
    );

    expect(changes).toMatchObject([
        { kind: 'value', before: 'cover.jpg', after: '' },
        { kind: 'list', removed: ['Rina Santoso'], added: ['Entry 14'] },
    ]);
});

test('rich text is compared by its words, and formatting alone says so', () => {
    const body = [field('body', 'rich_text')];

    expect(
        entryChanges(
            body,
            { body: '<p>Hi there</p>' },
            { body: '<p>Hi <b>you</b></p>' },
            names,
        ),
    ).toMatchObject([
        {
            formattingOnly: false,
            parts: [
                { kind: 'same', text: 'Hi ' },
                { kind: 'removed', text: 'there' },
                { kind: 'added', text: 'you' },
            ],
        },
    ]);
    expect(
        entryChanges(
            body,
            { body: '<p>Hi</p>' },
            { body: '<p><b>Hi</b></p>' },
            names,
        ),
    ).toMatchObject([{ formattingOnly: true }]);
});

test('empty values and numbers stored as text are the same', () => {
    expect(sameValue(null, '')).toBe(true);
    expect(sameValue(undefined, [])).toBe(true);
    expect(sameValue(12, '12')).toBe(true);
    expect(sameValue(0, null)).toBe(false);
    expect(sameValue(['a', 'b'], ['b', 'a'])).toBe(false);
});

const inside = (key: string, type: string, label: string) => ({
    key,
    label,
    type,
    helper: null,
    required: false,
    settings: {},
    link_text: null,
});

const type = (
    key: string,
    label: string,
    fields: BlockTypeJson['fields'],
): BlockTypeJson => ({ key, label, description: '', icon: '', fields });

const blockNames: EntryNames = {
    files: { 'aa-1': 'facade.jpg', 'bb-2': 'door.jpg' },
    links: {},
    blockTypes: [
        type('hero', 'Hero', [inside('title', 'text', 'Title')]),
        type('text', 'Text', [inside('body', 'rich_text', 'Text')]),
        type('picture', 'Picture', [
            inside('picture', 'file', 'Picture'),
            inside('wide', 'checkbox', 'Full width'),
        ]),
    ],
};

const hero = { id: 'h', type: 'hero', data: { title: 'Open every day' } };
const text = { id: 't', type: 'text', data: { body: '<p>We bake.</p>' } };
const picture = { id: 'p', type: 'picture', data: { picture: 'aa-1' } };

const content = field('content', 'blocks');

/** The block changes between two values of one blocks field. */
function blockChanges(before: unknown, after: unknown, names = blockNames) {
    const [change] = entryChanges(
        [content],
        { content: before },
        { content: after },
        names,
    );

    return change?.kind === 'blocks' ? change.blocks : [];
}

test('added and removed blocks come with their words', () => {
    expect(
        blockChanges(
            [hero, { ...picture, data: { picture: 'aa-1', wide: true } }],
            [hero, text],
        ),
    ).toEqual([
        {
            id: 'p',
            label: 'Picture',
            kind: 'removed',
            words: 'facade.jpg, Full width',
        },
        {
            id: 't',
            label: 'Text',
            kind: 'added',
            words: 'We bake.',
            hidden: false,
        },
    ]);
});

test('hiding a block is a change of its own, and so is showing it', () => {
    const away = { ...text, hidden: true };

    expect(blockChanges([hero, text], [hero, away])).toEqual([
        {
            id: 't',
            label: 'Text',
            kind: 'changed',
            from: null,
            to: null,
            visibility: 'hidden',
            values: [],
            contentsChanged: false,
        },
    ]);
    expect(blockChanges([away], [text])).toMatchObject([
        { id: 't', visibility: 'shown' },
    ]);
    expect(blockChanges([away], [away])).toEqual([]);
    expect(blockChanges([hero], [hero, away])).toMatchObject([
        { id: 't', kind: 'added', hidden: true },
    ]);
});

test('a block moved to the top is one move', () => {
    expect(
        blockChanges([hero, text, picture], [picture, hero, text]),
    ).toMatchObject([{ id: 'p', kind: 'changed', from: 3, to: 1, values: [] }]);
});

test('of blocks that traded places, the one in the middle stayed', () => {
    expect(
        blockChanges([hero, text, picture], [picture, text, hero]),
    ).toMatchObject([
        { id: 'p', from: 3, to: 1 },
        { id: 'h', from: 1, to: 3 },
    ]);
});

test('removing the first block moves no other', () => {
    expect(blockChanges([hero, text, picture], [text, picture])).toMatchObject([
        { id: 'h', kind: 'removed' },
    ]);
});

test('a value of a block shows what changed in it', () => {
    expect(
        blockChanges(
            [hero, picture],
            [
                { ...hero, data: { title: 'Open again every day' } },
                { ...picture, data: { picture: 'bb-2' } },
            ],
        ),
    ).toMatchObject([
        {
            id: 'h',
            from: null,
            to: null,
            contentsChanged: false,
            values: [
                {
                    field: { label: 'Title' },
                    kind: 'text',
                    parts: [
                        { kind: 'same', text: 'Open ' },
                        { kind: 'added', text: 'again ' },
                        { kind: 'same', text: 'every day' },
                    ],
                },
            ],
        },
        {
            id: 'p',
            values: [
                { kind: 'value', before: 'facade.jpg', after: 'door.jpg' },
            ],
        },
    ]);
});

test('the order of keys and a value left out are no change', () => {
    const stored = [
        { data: { picture: 'aa-1', wide: null }, type: 'picture', id: 'p' },
    ];

    expect(
        entryChanges(
            [content],
            { content: [picture] },
            { content: stored },
            blockNames,
        ),
    ).toEqual([]);
});

test('a value nobody filled in is the same as one that was not there', () => {
    const held = (data: Record<string, unknown>) => [{ data }];

    expect(sameValue(held({ a: 'x' }), held({ a: 'x', b: null }))).toBe(true);
    expect(sameValue(held({ a: 'x' }), held({ a: 'x', b: 'y' }))).toBe(false);
    // In a list the place counts.
    expect(sameValue(['x'], [null, 'x'])).toBe(false);
});

test('a block of an unknown type says only that its contents changed', () => {
    const gone = { id: 'g', type: 'shop.product', data: { sku: 'A1', at: 1 } };

    expect(
        blockChanges([gone], [{ ...gone, data: { at: 1, sku: 'A1' } }]),
    ).toEqual([]);
    expect(
        blockChanges([gone, hero], [hero, { ...gone, data: { sku: 'B2' } }]),
    ).toMatchObject([{ id: 'g', label: 'shop.product', from: 1, to: 2 }]);
    expect(blockChanges([gone], [{ ...gone, data: { sku: 'B2' } }])).toEqual([
        {
            id: 'g',
            label: 'shop.product',
            kind: 'changed',
            from: null,
            to: null,
            values: [],
            visibility: null,
            contentsChanged: true,
        },
    ]);
});

test('another type under the same id is another block', () => {
    expect(blockChanges([hero], [{ ...text, id: 'h' }])).toMatchObject([
        { kind: 'removed', label: 'Hero', words: 'Open every day' },
        { kind: 'added', label: 'Text' },
    ]);
});

test('an old rich text is compared with the list it became', () => {
    const first = { id: 'imported', type: 'text', data: { body: '<p>Hi</p>' } };

    // Stored another way, with the same words.
    expect(
        entryChanges(
            [content],
            { content: '<p>Hi</p>' },
            { content: [first] },
            blockNames,
        ),
    ).toEqual([]);
    expect(
        blockChanges('<p>Hi</p>', [
            hero,
            { ...first, data: { body: '<p>Hi there</p>' } },
        ]),
    ).toMatchObject([
        { id: 'h', kind: 'added' },
        { id: 'imported', values: [{ kind: 'text' }] },
    ]);
});
