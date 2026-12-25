import type { EntryNames, EntryValues } from '@/lib/entryDiff';
import { index, show } from '@/routes/admin/models/entries/versions';

export type VersionAuthor = {
    /** `system` is StarSystem itself, `unknown` a save from before it was kept. */
    kind: 'person' | 'former' | 'key' | 'system' | 'unknown';
    name: string | null;
};

export type VersionRow = {
    version: number;
    saved_at: string | null;
    saved_by: VersionAuthor;
    /** The labels of the fields this version changed. */
    changed: string[];
    latest: boolean;
};

export type VersionLimits = { days: number; count: number };

export type VersionPage = {
    data: VersionRow[];
    /** Ask for versions older than this one, or null when there are none. */
    next: number | null;
    /** How many older versions this account may delete. */
    deletable: number;
    limits: VersionLimits;
};

/** Why restoring leaves a field as it is: VersionRestorer's reasons. */
export type KeptReason = 'added' | 'hidden' | 'published' | 'refused';

export type VersionDetail = EntryNames & {
    version: number;
    values: EntryValues;
    /** The version before it, or null when there is none any more. */
    before: EntryValues | null;
    now: EntryValues;
    latest: number;
    /** What it held in fields the model no longer has. */
    removed: { label: string; type: string; value: unknown }[];
    may_restore: boolean;
    /** Why this published entry can't be restored by this account. */
    refused: string | null;
    kept: Record<string, KeptReason>;
};

async function read<T>(url: string): Promise<T> {
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw new Error(
            `The history could not be loaded (${response.status}).`,
        );
    }

    return (await response.json()) as T;
}

export function listVersions(
    modelId: number,
    entryId: number,
    before?: number,
): Promise<VersionPage> {
    return read(
        index({ model: modelId, entry: entryId }, { query: { before } }).url,
    );
}

export function readVersion(
    modelId: number,
    entryId: number,
    version: number,
): Promise<VersionDetail> {
    return read(show({ model: modelId, entry: entryId, version }).url);
}

export function authorName(author: VersionAuthor): string {
    switch (author.kind) {
        case 'person':
            return author.name ?? 'Unknown';
        case 'former':
            return 'A former member';
        case 'key':
            return author.name ?? 'An API key';
        case 'system':
            return 'StarSystem';
        default:
            return 'Unknown';
    }
}
