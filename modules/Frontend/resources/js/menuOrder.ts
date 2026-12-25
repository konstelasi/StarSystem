/**
 * The order of the menu as the Website page changes it. Home is always first,
 * so it is not among these lines.
 */

export type MenuLine = {
    /** Names the page or list the line leads to. */
    key: string;
    label: string;
};

const keysOf = (lines: MenuLine[]): string[] => lines.map((line) => line.key);

/** The lines in the order chosen here, or as saved while none is chosen. */
export function inOrder(saved: MenuLine[], chosen: string[]): MenuLine[] {
    const places = new Map(chosen.map((key, place) => [key, place]));
    const placeOf = (line: MenuLine) => places.get(line.key) ?? chosen.length;

    // The sort is stable, so a line without a place stays after the others.
    return [...saved].sort((a, b) => placeOf(a) - placeOf(b));
}

/**
 * The order with one line a place higher or lower, or an empty list when that
 * is the saved order again and there is nothing to save.
 */
export function moveLine(
    saved: MenuLine[],
    chosen: string[],
    key: string,
    by: -1 | 1,
): string[] {
    const keys = keysOf(inOrder(saved, chosen));
    const from = keys.indexOf(key);
    const to = from + by;

    if (from < 0 || to < 0 || to >= keys.length) {
        return chosen;
    }

    [keys[from], keys[to]] = [keys[to], keys[from]];

    return keys.join() === keysOf(saved).join() ? [] : keys;
}
