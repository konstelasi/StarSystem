import { expect, test } from 'vite-plus/test';
import { diffText, withoutLongStretches } from '@/lib/textDiff';
import type { DiffPart } from '@/lib/textDiff';

const without = (kind: DiffPart['kind'], parts: DiffPart[]) =>
    parts
        .filter((part) => part.kind !== kind)
        .map((part) => part.text)
        .join('');

test('one changed word is struck through and its replacement follows', () => {
    expect(diffText('The red fox ran.', 'The blue fox ran.')).toEqual([
        { kind: 'same', text: 'The ' },
        { kind: 'removed', text: 'red' },
        { kind: 'added', text: 'blue' },
        { kind: 'same', text: ' fox ran.' },
    ]);
});

test('a rewritten phrase reads as one phrase', () => {
    expect(diffText('a red fox here', 'a blue cat here')).toEqual([
        { kind: 'same', text: 'a ' },
        { kind: 'removed', text: 'red fox' },
        { kind: 'added', text: 'blue cat' },
        { kind: 'same', text: ' here' },
    ]);
});

test('equal, emptied and filled texts', () => {
    expect(diffText('Same', 'Same')).toEqual([{ kind: 'same', text: 'Same' }]);
    expect(diffText('Gone now', '')).toEqual([
        { kind: 'removed', text: 'Gone now' },
    ]);
    expect(diffText('', 'Baru, é')).toEqual([
        { kind: 'added', text: 'Baru, é' },
    ]);
    expect(diffText('', '')).toEqual([]);
});

test('the parts always add up to both texts', () => {
    const words = ['one', 'two', 'three', '.', '\n', 'four'];
    let seed = 7;
    const next = (most: number) =>
        (seed = (seed * 1103515245 + 12345) % 2147483648) % most;
    const text = () =>
        Array.from({ length: next(25) }, () => words[next(6)]).join(' ');

    for (let i = 0; i < 300; i++) {
        const [before, after] = [text(), text()];
        const parts = diffText(before, after);

        expect(without('added', parts)).toBe(before);
        expect(without('removed', parts)).toBe(after);
    }
});

test('two long unrelated texts are shown one after the other', () => {
    const before = Array.from({ length: 2000 }, (_, i) => `a${i}`).join(' ');
    const after = Array.from({ length: 2000 }, (_, i) => `b${i}`).join('-');

    expect(diffText(before, after)).toEqual([
        { kind: 'removed', text: before },
        { kind: 'added', text: after },
    ]);
});

test('a long unchanged stretch keeps only what stands next to a change', () => {
    const long = 'word '.repeat(200);
    const [head, , , tail] = withoutLongStretches(
        diffText(`${long}old ${long}`, `${long}new ${long}`),
    );

    expect(head.text.startsWith('…')).toBe(true);
    expect(head.text.endsWith('word ')).toBe(true);
    expect(head.text.length).toBeLessThan(140);
    expect(tail.text.endsWith('…')).toBe(true);
});
