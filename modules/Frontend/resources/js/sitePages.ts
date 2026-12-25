/**
 * The pages at the root address, as the Website page offers them for the home
 * page and the page with the contact form.
 */

export type RootPage = {
    address: string;
    title: string;
    /** Whether visitors can open it. */
    published: boolean;
};

export type PageList = {
    model_id: number;
    /** False when there are more pages than the list holds. */
    complete: boolean;
    /** False when the account sees only the pages visitors can open. */
    drafts: boolean;
    rows: RootPage[];
};

type SavedRow = {
    path: string;
    model_id: number | null;
    slug_field: string | null;
};

/**
 * The pages to choose from, or null when the address has to be typed: there is
 * no list, it holds only some of the pages, or the row at the root address has
 * another model or address field than the one saved, which the list was made of.
 */
export function pagesToChoose(
    list: PageList | null,
    saved: SavedRow[],
    typed: SavedRow[],
): RootPage[] | null {
    const before = saved.find((row) => row.path === '');
    const now = typed.find((row) => row.path === '');

    if (list === null || !list.complete || before === undefined) {
        return null;
    }

    return now?.model_id === list.model_id &&
        now.slug_field === before.slug_field
        ? list.rows
        : null;
}

/**
 * The choices after "none". A chosen address that no listed page has stays, so
 * saving doesn't lose it. Without the drafts, the list can't tell whether a
 * page has it.
 */
export function pageChoices(
    pages: RootPage[],
    chosen: string,
    drafts: boolean,
): { value: string; label: string }[] {
    const choices = pages.map((page) => ({
        value: page.address,
        label:
            (page.title === ''
                ? page.address
                : `${page.title} (${page.address})`) +
            (page.published ? '' : ' (draft)'),
    }));

    if (chosen !== '' && !pages.some((page) => page.address === chosen)) {
        choices.push({
            value: chosen,
            label: drafts
                ? `${chosen} (no page has this address)`
                : `${chosen} (not online, or no page has it)`,
        });
    }

    return choices;
}
