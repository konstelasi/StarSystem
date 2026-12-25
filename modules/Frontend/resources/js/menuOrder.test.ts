import { describe, expect, it } from 'vite-plus/test';
import { inOrder, moveLine } from './menuOrder';

const saved = [
    { key: 'page:2', label: 'Contact' },
    { key: 'page:5', label: 'Services' },
    { key: 'list:1', label: 'Journal' },
];

const labels = (chosen: string[]) =>
    inOrder(saved, chosen).map((line) => line.label);

describe('inOrder', () => {
    it('keeps the saved order until one is chosen', () => {
        expect(labels([])).toEqual(['Contact', 'Services', 'Journal']);
    });

    it('puts a line with no chosen place after the others', () => {
        expect(labels(['list:1', 'page:9', 'page:2'])).toEqual([
            'Journal',
            'Contact',
            'Services',
        ]);
    });
});

describe('moveLine', () => {
    it('moves a line one place', () => {
        const up = moveLine(saved, [], 'page:5', -1);

        expect(up).toEqual(['page:5', 'page:2', 'list:1']);
        expect(moveLine(saved, up, 'page:2', 1)).toEqual([
            'page:5',
            'list:1',
            'page:2',
        ]);
    });

    it('leaves nothing to save once the saved order is back', () => {
        const down = moveLine(saved, [], 'page:2', 1);

        expect(moveLine(saved, down, 'page:2', -1)).toEqual([]);
    });

    it('does not move a line past either end', () => {
        expect(moveLine(saved, [], 'page:2', -1)).toEqual([]);
        expect(moveLine(saved, [], 'list:1', 1)).toEqual([]);
    });
});
