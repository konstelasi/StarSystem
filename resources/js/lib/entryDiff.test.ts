import { expect, test } from 'vite-plus/test';
import { entryChanges, sameValue } from '@/lib/entryDiff';
import type { EntryNames } from '@/lib/entryDiff';
import type { FieldSpecJson } from '@/types/schema';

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
