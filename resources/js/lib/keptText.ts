/**
 * Text typed into an entry form and not saved, kept in this browser so it can
 * be put back after a session ends or a tab is closed. It never goes to the
 * server from here.
 *
 * Every use of the store is inside a try, since a private window and a full
 * store both throw.
 */

export type KeptText = {
    /** Told apart from the text other visits and tabs keep for the place. */
    id: string;
    /** When it was kept, in milliseconds. */
    at: number;
    /** The version of the entry it was typed over, null for a new entry. */
    version: number | null;
    /** Only the fields that were changed, by key. */
    fields: Record<string, { type: string; value: unknown }>;
    /** What goes with a save beside the fields. */
    extra: Record<string, unknown>;
    /** Set on what the form held until another text was put back over it. */
    replaced?: boolean;
};

const PREFIX = 'starsystem.kept.';
const CLEARED = 'starsystem.kept-cleared';
const DAYS_KEPT = 7;

/**
 * One account's text for one place: an entry's id, `new`, or `copy-` and the
 * id of the original. A model belongs to one site, so it names the site too.
 */
export function keptKey(
    userId: number,
    modelId: number,
    place: number | string,
): string {
    return `${PREFIX}${userId}.${modelId}.${place}`;
}

/** Replaces everything kept under this key, and no texts remove it. */
export function keep(key: string, texts: KeptText[]): void {
    if (texts.length === 0) {
        forget(key);

        return;
    }

    try {
        localStorage.setItem(key, JSON.stringify({ v: 1, texts }));
    } catch {
        // What was there stays, and the new text is only in the form.
    }
}

function isObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function readable(text: unknown): text is KeptText {
    return (
        isObject(text) &&
        typeof text.id === 'string' &&
        typeof text.at === 'number' &&
        Date.now() - text.at < DAYS_KEPT * 24 * 60 * 60 * 1000 &&
        isObject(text.fields) &&
        Object.values(text.fields).every(
            (field) => isObject(field) && typeof field.type === 'string',
        ) &&
        isObject(text.extra)
    );
}

/**
 * The texts kept under this key. Each has its own seven days, and what is too
 * old or unreadable counts as nothing and is removed.
 */
export function kept(key: string): KeptText[] {
    try {
        const stored = localStorage.getItem(key);

        if (stored === null) {
            return [];
        }

        const found: unknown = JSON.parse(stored);

        if (isObject(found) && found.v === 1 && Array.isArray(found.texts)) {
            const texts = found.texts.filter(readable);

            if (texts.length === 0 || texts.length < found.texts.length) {
                keep(key, texts);
            }

            return texts;
        }
    } catch {
        // Not text this can read.
    }

    forget(key);

    return [];
}

export function forget(key: string): void {
    try {
        localStorage.removeItem(key);
    } catch {
        // A store that can't be written to holds nothing of ours.
    }
}

function keys(): string[] {
    try {
        return Array.from({ length: localStorage.length }, (_, index) =>
            localStorage.key(index),
        ).filter((key): key is string => key?.startsWith(PREFIX) === true);
    } catch {
        return [];
    }
}

/**
 * For signing out, since people share computers. It also notes when, so a
 * form still open in another tab keeps nothing more.
 */
export function forgetAll(): void {
    keys().forEach(forget);

    try {
        localStorage.setItem(CLEARED, String(Date.now()));
    } catch {
        // As in keep().
    }
}

export function clearedSince(time: number): boolean {
    try {
        return Number(localStorage.getItem(CLEARED) ?? 0) >= time;
    } catch {
        return false;
    }
}

/** Removes what is past keeping, including text nobody came back for. */
export function forgetOld(): void {
    keys().forEach(kept);
}
