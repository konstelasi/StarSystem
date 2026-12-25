// @vitest-environment page
import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test';
import {
    clearedSince,
    forgetAll,
    forgetOld,
    keep,
    kept,
    keptKey,
} from '@/lib/keptText';

const KEY = keptKey(3, 7, 'copy-12');

const text = {
    id: 'one',
    at: new Date('2026-12-26T10:00:00Z').getTime(),
    version: 2,
    fields: { title: { type: 'text', value: 'Roti' } },
    extra: {},
};

beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(text.at);
    localStorage.clear();
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

test('the key names the account, the model and the place', () => {
    expect(KEY).toBe('starsystem.kept.3.7.copy-12');
});

test('text is kept for seven days', () => {
    keep(KEY, [text]);
    vi.advanceTimersByTime(7 * 24 * 60 * 60 * 1000 - 1);
    expect(kept(KEY)).toEqual([text]);

    vi.advanceTimersByTime(1);
    expect(kept(KEY)).toEqual([]);
    expect(localStorage.length).toBe(0);
});

test('each text has its own seven days, wherever it stands', () => {
    const older = { ...text, id: 'two', at: text.at - 86400000 };

    keep(KEY, [older, text]);
    expect(kept(KEY)).toEqual([older, text]);

    vi.advanceTimersByTime(6 * 86400000);
    expect(kept(KEY)).toEqual([text]);
    expect(localStorage.getItem(KEY)).not.toContain('two');
});

test('old text goes even when its form is never opened again', () => {
    keep(KEY, [{ ...text, at: text.at - 8 * 24 * 60 * 60 * 1000 }]);
    keep(keptKey(3, 7, 'new'), [text]);
    localStorage.setItem('appearance', 'dark');

    forgetOld();

    expect(localStorage.getItem(KEY)).toBeNull();
    expect(localStorage.length).toBe(2);
});

test.each([
    'not json',
    'null',
    '{"v":2}',
    '{"v":1,"texts":[{"id":"a","at":"today","fields":{},"extra":{}}]}',
    `{"v":1,"texts":[{"id":"a","at":${text.at},"fields":{"title":5},"extra":{}}]}`,
])('%s counts as nothing and is removed', (broken) => {
    localStorage.setItem(KEY, broken);

    expect(kept(KEY)).toEqual([]);
    expect(localStorage.getItem(KEY)).toBeNull();
});

test('a store that throws changes nothing else', () => {
    const fail = () => {
        throw new Error('The store is full.');
    };
    vi.stubGlobal('localStorage', {
        getItem: fail,
        setItem: fail,
        removeItem: fail,
        key: fail,
        get length(): number {
            return fail();
        },
    });

    expect(() => keep(KEY, [text])).not.toThrow();
    expect(kept(KEY)).toEqual([]);
    expect(forgetAll).not.toThrow();
    expect(forgetOld).not.toThrow();
    expect(clearedSince(0)).toBe(false);
});

test('signing out removes every kept text and nothing else', () => {
    keep(KEY, [text]);
    keep(keptKey(4, 9, 1), [text]);
    localStorage.setItem('appearance', 'dark');

    forgetAll();

    expect(kept(KEY)).toEqual([]);
    expect(kept(keptKey(4, 9, 1))).toEqual([]);
    expect(localStorage.getItem('appearance')).toBe('dark');
    expect(clearedSince(text.at)).toBe(true);
    expect(clearedSince(text.at + 1)).toBe(false);
});
