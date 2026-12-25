import { expect, test } from 'vite-plus/test';
import {
    blockField,
    duplicate,
    move,
    newBlock,
    readBlocks,
    summary,
} from '@/lib/blocks';
import type { Block, BlockTypeJson } from '@/types/schema';

const value = (
    key: string,
    type: string,
    settings: Record<string, unknown> = {},
) => ({
    key,
    label: key,
    type,
    helper: null,
    required: false,
    settings,
    link_text: null,
});

const gallery: BlockTypeJson = {
    key: 'gallery',
    label: 'Gallery',
    description: 'Several pictures side by side.',
    icon: 'images',
    fields: [
        value('pictures', 'file', { multiple: true, accept: ['image/*'] }),
        value('caption', 'text'),
    ],
};

const text: BlockTypeJson = {
    key: 'text',
    label: 'Text',
    description: 'Text.',
    icon: 'pilcrow',
    fields: [value('body', 'rich_text')],
};

const block = (id: string, data: Block['data'] = {}): Block => ({
    id,
    type: 'text',
    data,
});

const names = (blocks: Block[]) => blocks.map((found) => found.id);

test('a stored value is read as the server reads it', () => {
    expect(readBlocks('<p>Hi</p>')).toEqual([
        { id: 'imported', type: 'text', data: { body: '<p>Hi</p>' } },
    ]);
    expect(readBlocks('')).toEqual([]);
    expect(readBlocks(null)).toEqual([]);
    expect(
        readBlocks([
            'no block',
            { type: 3 },
            { type: 'text', data: [] },
            { id: 'aaaaaaaa', type: 'shop.product', data: { a: 1 } },
        ]),
    ).toEqual([
        { id: '_0', type: 'text', data: {} },
        { id: 'aaaaaaaa', type: 'shop.product', data: { a: 1 } },
    ]);
});

test('reading twice gives the same list, so the form does not look changed', () => {
    const stored = [{ type: 'text' }, { id: 'x', type: 'text' }];

    expect(readBlocks(stored)).toEqual(readBlocks(stored));
});

test('a new block has an id of its own and every value empty', () => {
    const made = newBlock(gallery, []);

    expect(made.id).toMatch(/^[a-z0-9]{8}$/);
    expect(made).toMatchObject({
        type: 'gallery',
        data: { pictures: [], caption: '' },
    });
    expect(newBlock(gallery, [made]).id).not.toBe(made.id);
});

test('a block moves and the list it came from stays', () => {
    const list = [block('a'), block('b'), block('c')];

    expect(names(move(list, 2, 0))).toEqual(['c', 'a', 'b']);
    expect(names(move(list, 0, 1))).toEqual(['b', 'a', 'c']);
    expect(move(list, 0, -1)).toBe(list);
    expect(move(list, 3, 0)).toBe(list);
    expect(names(list)).toEqual(['a', 'b', 'c']);
});

test('a copy goes under the block with its own values and id', () => {
    const list = [block('a', { body: ['x'] }), block('b')];
    const after = duplicate(list, 0);

    expect(after).toHaveLength(3);
    expect(after[1].id).not.toBe('a');
    expect(after[1].data).toEqual(list[0].data);
    expect(after[1].data).not.toBe(list[0].data);
    expect(after[2].id).toBe('b');
});

test('a closed block says what it holds', () => {
    expect(
        summary(
            block('a', { body: '<p>From Monday</p><p>we bake.</p>' }),
            text,
        ),
    ).toBe('From Monday we bake.');
    expect(summary(block('a', { body: 'x'.repeat(100) }), text)).toHaveLength(
        80,
    );
    expect(
        summary(
            block('g', { pictures: ['1', '2', '3'], caption: '' }),
            gallery,
        ),
    ).toBe('3 pictures');
    expect(summary(block('g', { pictures: ['1'] }), gallery)).toBe('1 picture');
    expect(summary(block('g', {}), gallery)).toBe('');
    expect(summary(block('u', { body: 'hidden' }), undefined)).toBe('');
});

test('a value is drawn as a field named after its block', () => {
    expect(blockField('k3f9a2c1', gallery.fields[1])).toMatchObject({
        uuid: 'k3f9a2c1-caption',
        key: 'caption',
        type: 'text',
        helper: undefined,
    });
});
