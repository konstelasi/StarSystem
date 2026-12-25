const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 365 * 24 * 60 * 60],
    ['month', 30 * 24 * 60 * 60],
    ['day', 24 * 60 * 60],
    ['hour', 60 * 60],
    ['minute', 60],
];

/**
 * "3 days ago", "in 2 hours", or "just now" under a minute, in the
 * browser's language. `now` and `locale` are for tests.
 */
export function relativeTime(
    iso: string,
    now: number = Date.now(),
    locale?: string,
): string {
    const seconds = Math.round((new Date(iso).getTime() - now) / 1000);
    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });

    for (const [unit, size] of UNITS) {
        if (Math.abs(seconds) >= size) {
            return format.format(Math.trunc(seconds / size), unit);
        }
    }

    return 'just now';
}

/**
 * A moment as the clock of another time zone shows it, or null when that is
 * the same as here or the browser doesn't know the zone. `here` and `locale`
 * are for tests.
 */
export function inTimeZone(
    iso: string,
    zone: string,
    here?: string,
    locale?: string,
): string | null {
    const date = new Date(iso);
    const write = (timeZone?: string) =>
        date.toLocaleString(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
            timeZone,
        });

    try {
        const there = write(zone);

        return Number.isNaN(date.getTime()) || there === write(here)
            ? null
            : there;
    } catch {
        return null;
    }
}

/**
 * What a date box asks a list for: a date, null for no date, or undefined
 * while its year is still being typed. A browser reports each digit of the
 * year as a whole date, such as the year 2 on the way to 2026.
 */
export function filterDate(value: string): string | null | undefined {
    if (value === '') {
        return null;
    }

    return /^[2-9]\d{3}-/.test(value) ? value : undefined;
}
