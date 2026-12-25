import { describe, expect, it } from 'vitest';
import { copyValues } from '@/lib/entryCopy';
import type { FieldSpecJson } from '@/types/schema';

const field = (key: string, type: string): FieldSpecJson => ({
    uuid: key,
    key,
    label: key,
    type,
    required: false,
    filterable: false,
    shown_in_list: false,
    layout_slot: null,
    settings: {},
});

describe('copyValues', () => {
    it('gives the blocks new ids and says where each came from', () => {
        const body = [
            { id: 'hero0001', type: 'hero', data: { title: 'Bread' } },
            {
                id: 'gone0001',
                type: 'shop.product',
                data: { sku: 'A1' },
                hidden: true,
            },
        ];

        const { values, blockIds } = copyValues([field('body', 'blocks')], {
            body,
        });
        const copies = values.body as typeof body;
        const ids = copies.map((block) => block.id);

        expect(ids).not.toContain('hero0001');
        expect(ids).not.toContain('gone0001');
        expect(new Set(ids).size).toBe(2);
        expect(copies.map((block) => block.data)).toEqual(
            body.map((block) => block.data),
        );
        expect(copies.map((block) => 'hidden' in block)).toEqual([false, true]);
        expect(blockIds).toEqual({
            body: { [ids[0]]: 'hero0001', [ids[1]]: 'gone0001' },
        });
    });

    it('puts every other value in the shape its input expects', () => {
        const { values, blockIds } = copyValues(
            [field('published', 'checkbox'), field('address', 'text')],
            { published: false, address: null },
        );

        expect(values).toEqual({ published: false, address: '' });
        expect(blockIds).toEqual({});
    });
});
