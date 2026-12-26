/** A field the entry list can be filtered by. */
export type FilterField = {
    key: string;
    label: string;
    kind: 'text' | 'choice' | 'boolean' | 'number' | 'date' | 'link';
    /** StarDust is still indexing it, so it is shown switched off. */
    waiting: boolean;
    options?: { value: string; label: string }[];
    link?: { model_id: number; label_field: string; text: string | null };
};

export type FilterValues = Record<
    string,
    string | { from?: string; to?: string }
>;

export type EntryFilters = {
    fields: FilterField[];
    /** What the list is filtered by now, by field key. */
    values: FilterValues;
    state: 'draft' | 'published' | null;
    /** Whether the model has drafts to tell apart. */
    hasState: boolean;
    stateWaits: boolean;
};

/** What publishing several entries at once left as it was, and why. */
export type LeftEntries = {
    title: string;
    entries: {
        id: number;
        name: string;
        reason: string;
        /** Where to fix it. Null for an entry that is gone or in the trash. */
        url: string | null;
    }[];
};
