/**
 * The Public access page's rows, and the choices it makes for a person before
 * they do. The server checks every change again.
 */

export type PublishedBox = {
    uuid: string;
    label: string;
    /** Why it can't publish entries, or null when it can. */
    problem: string | null;
};

export type PublicAccessModel = {
    id: number;
    label: string;
    public: boolean;
    published_field: string | null;
    /** Why a model someone made public is private all the same. */
    problem: string | null;
    fields: string[];
    checkboxes: PublishedBox[];
    /** Whether this account may view the entries it would show to everyone. */
    may_open: boolean;
};

/**
 * What the dialog starts on. A public model keeps what it has. Any other
 * starts on a checkbox when one can be used, so opening it without reading
 * closely hides drafts and doesn't show them.
 */
export function firstChoice(model: PublicAccessModel): string | null {
    return model.public
        ? model.published_field
        : (model.checkboxes.find((box) => box.problem === null)?.uuid ?? null);
}

/** What a public model shows, in a few words. */
export function shown(model: PublicAccessModel): string {
    const box = model.checkboxes.find(
        (candidate) => candidate.uuid === model.published_field,
    );

    return box === undefined
        ? 'Every entry is shown'
        : `Entries with ${box.label} ticked are shown`;
}
