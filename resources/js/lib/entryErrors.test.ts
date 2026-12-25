import { expect, test } from 'vite-plus/test';
import {
    errorsPerSlot,
    firstError,
    insideById,
    sortErrors,
} from '@/lib/entryErrors';
import type { FieldSpecJson, ModelSchemaJson } from '@/types/schema';

function field(key: string, slot: string | null): FieldSpecJson {
    return {
        uuid: `uuid-${key}`,
        key,
        label: key,
        type: 'text',
        required: true,
        filterable: false,
        shown_in_list: false,
        layout_slot: slot,
        settings: {},
    } as FieldSpecJson;
}

// title sits outside any block; a tabs block holds "summary" on its first
// tab and "body" and "byline" on its second.
const schema: ModelSchemaJson = {
    version: 1,
    model: { slug: 'articles', label: 'Articles' },
    layout: [
        {
            id: 'tabs-1',
            kind: 'tabs',
            slots: [{ id: 'tab-a' }, { id: 'tab-b' }],
        },
    ],
    fields: [
        field('body', 'tab-b'),
        field('title', null),
        field('byline', 'tab-b'),
        field('summary', 'tab-a'),
    ],
};

test('the first error is found in form order, not schema order', () => {
    expect(firstError(schema, { body: 'x', summary: 'x' })?.field.key).toBe(
        'summary',
    );
    expect(firstError(schema, { body: 'x', title: 'x' })?.field.key).toBe(
        'title',
    );
});

test('the first error knows its tab', () => {
    const place = firstError(schema, { byline: 'x' });

    expect(place?.blockId).toBe('tabs-1');
    expect(place?.slotId).toBe('tab-b');
});

test('no errors means nothing to open', () => {
    expect(firstError(schema, {})).toBeNull();
});

test('errors are counted per tab', () => {
    expect(
        errorsPerSlot(schema, { body: 'x', byline: 'x', title: 'x' }),
    ).toEqual({ 'tab-b': 2 });
});

test('an error on one item of a list shows on its field', () => {
    expect(
        sortErrors(schema, {
            'fields.body.0': 'first',
            'fields.body.1': 'second',
        }),
    ).toEqual({
        fields: { body: 'first' },
        inside: { body: { '0': 'first', '1': 'second' } },
        form: null,
    });
});

test('an error on a value of a block is kept with its place', () => {
    expect(
        sortErrors(schema, {
            'fields.body.1.data.title': 'Title in block 2 (Hero) is required.',
            'fields.title': 'x',
        }).inside,
    ).toEqual({
        body: { '1.data.title': 'Title in block 2 (Hero) is required.' },
    });
});

test('what was said about a block is kept under its id', () => {
    const blocks = [
        { id: 'aaaa1111', type: 'text', data: {} },
        { id: 'bbbb2222', type: 'hero', data: {} },
    ];

    // There is no third block, so that message has nowhere to go.
    expect(
        insideById(
            { '1.data.title': 'Title is required.', '0': 'x', '2.data': 'y' },
            blocks,
        ),
    ).toEqual({ 'bbbb2222.data.title': 'Title is required.', aaaa1111: 'x' });
});

test('an error no field can show is kept for the form', () => {
    expect(
        sortErrors(schema, {
            'fields.gone': 'no such field',
            form: 'later',
            'fields.title': 'x',
        }),
    ).toEqual({
        fields: { title: 'x' },
        inside: {},
        form: 'no such field',
    });
});
