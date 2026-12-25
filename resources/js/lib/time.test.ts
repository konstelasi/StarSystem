import { expect, test } from 'vite-plus/test';
import { filterDate, inTimeZone, relativeTime } from '@/lib/time';

const now = Date.parse('2026-10-14T12:00:00Z');

test('under a minute reads as just now', () => {
    expect(relativeTime('2026-10-14T11:59:30Z', now, 'en')).toBe('just now');
});

test('the largest whole unit is used', () => {
    expect(relativeTime('2026-10-14T09:00:00Z', now, 'en')).toBe('3 hours ago');
    expect(relativeTime('2026-10-11T12:00:00Z', now, 'en')).toBe('3 days ago');
});

test('a moment is written for another time zone only when it differs', () => {
    const at = (zone: string, iso = '2027-03-05T20:30:00Z') =>
        inTimeZone(iso, zone, 'Asia/Jakarta', 'en-GB');

    expect(at('UTC')).toBe('5 Mar 2027, 20:30');
    expect(at('Asia/Bangkok')).toBeNull();
    expect(at('Mars/Olympus')).toBeNull();
    expect(at('UTC', 'not a date')).toBeNull();
});

test('a date filter waits until its year has been typed', () => {
    expect(filterDate('0002-12-25')).toBeUndefined();
    expect(filterDate('0202-12-25')).toBeUndefined();
    expect(filterDate('2026-12-25')).toBe('2026-12-25');
    expect(filterDate('')).toBeNull();
});
