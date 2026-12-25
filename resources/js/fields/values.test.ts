import { expect, test } from 'vite-plus/test';
import { formValue, initialValue } from '@/fields/values';
import type { FieldSpecJson } from '@/types/schema';

function field(
    type: string,
    settings: Record<string, unknown> = {},
): FieldSpecJson {
    return {
        uuid: '10000000-0000-4000-8000-000000000001',
        key: 'value',
        label: 'Value',
        type,
        required: false,
        filterable: false,
        layout_slot: null,
        settings,
    } as FieldSpecJson;
}

test('a stored checkbox becomes a boolean', () => {
    expect(formValue(field('checkbox'), 1)).toBe(true);
    expect(formValue(field('checkbox'), 0)).toBe(false);
});

test('a stored datetime is read as UTC', () => {
    expect(formValue(field('datetime'), '2026-10-14 05:30:00')).toBe(
        '2026-10-14T05:30:00Z',
    );
});

test('a stored date-only value keeps just the date', () => {
    expect(
        formValue(
            field('datetime', { date_only: true }),
            '2026-10-14 00:00:00',
        ),
    ).toBe('2026-10-14');
});

test('a missing value is shown empty', () => {
    expect(formValue(field('text'), undefined)).toBe('');
    expect(formValue(field('checkboxes'), null)).toEqual([]);
});

test('a default fills a new entry and never a stored one', () => {
    const title = field('text', { default: 'Untitled' });
    const published = field('checkbox', { default: true });

    expect(initialValue(title)).toBe('Untitled');
    expect(initialValue(published)).toBe(true);
    expect(formValue(title, null)).toBe('');
    expect(formValue(published, undefined)).toBe(false);
});

test('a relation starts empty as one id or a list, by its setting', () => {
    expect(initialValue(field('relation'))).toBeNull();
    expect(initialValue(field('relation', { multiple: true }))).toEqual([]);
    expect(formValue(field('relation'), null)).toBeNull();
    expect(formValue(field('relation', { multiple: true }), undefined)).toEqual(
        [],
    );
});

test('a lone id becomes a list once a relation allows several', () => {
    expect(formValue(field('relation', { multiple: true }), 12)).toEqual([12]);
    expect(formValue(field('relation', { multiple: true }), [3, 7])).toEqual([
        3, 7,
    ]);
    expect(formValue(field('relation'), 12)).toBe(12);
});

test('a single text becomes a list once a field allows several', () => {
    for (const several of [
        field('checkboxes'),
        field('select', { multiple: true }),
        field('file', { multiple: true }),
    ]) {
        expect(formValue(several, 'a')).toEqual(['a']);
        expect(formValue(several, '')).toEqual([]);
        expect(formValue(several, ['a', 'b'])).toEqual(['a', 'b']);
    }
});

test('a list of one becomes its item once a field takes one', () => {
    expect(formValue(field('select'), ['a'])).toBe('a');
    expect(formValue(field('file'), ['a'])).toBe('a');
    expect(formValue(field('select'), ['a', 'b'])).toEqual(['a', 'b']);
});

test('other values pass through unchanged', () => {
    expect(formValue(field('text'), 'Hello')).toBe('Hello');
    expect(formValue(field('number'), 42)).toBe(42);
    expect(formValue(field('checkboxes'), ['a', 'b'])).toEqual(['a', 'b']);
});

test('blocks start empty and read old text as one block', () => {
    expect(initialValue(field('blocks'))).toEqual([]);
    expect(formValue(field('blocks'), null)).toEqual([]);
    expect(formValue(field('blocks'), '<p>Hi</p>')).toEqual([
        { id: 'imported', type: 'text', data: { body: '<p>Hi</p>' } },
    ]);
});
