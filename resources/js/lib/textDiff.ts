export type DiffPart = { kind: 'same' | 'added' | 'removed'; text: string };

/**
 * Most words two texts may differ by before they count as different texts.
 * The work grows with the square of this, and a comparison that struck
 * through and marked thousands of words would tell nobody anything.
 */
const MOST_EDITS = 1500;

/** Words, runs of space, and every other character on its own. */
function tokens(text: string): string[] {
    return text.match(/\s+|[\p{L}\p{N}\p{M}_]+|[^\s\p{L}\p{N}\p{M}_]/gu) ?? [];
}

/**
 * What was removed from and added to a text, word by word, in reading order.
 * The parts without the added ones make up `before`, and without the removed
 * ones make up `after`.
 */
export function diffText(before: string, after: string): DiffPart[] {
    const a = tokens(before);
    const b = tokens(after);

    let start = 0;

    while (start < a.length && start < b.length && a[start] === b[start]) {
        start++;
    }

    let end = 0;

    while (
        end < a.length - start &&
        end < b.length - start &&
        a[a.length - 1 - end] === b[b.length - 1 - end]
    ) {
        end++;
    }

    const oldWords = a.slice(start, a.length - end);
    const newWords = b.slice(start, b.length - end);

    return joined([
        ...a.slice(0, start).map(same),
        ...(edits(oldWords, newWords) ?? [
            { kind: 'removed', text: oldWords.join('') },
            { kind: 'added', text: newWords.join('') },
        ]),
        ...a.slice(a.length - end).map(same),
    ]);
}

const same = (text: string): DiffPart => ({ kind: 'same', text });

/**
 * Myers' algorithm: the fewest words to remove and add. `furthest` holds how
 * far into `a` each diagonal has come, and a copy of it per round is what the
 * way back is read from. Null when the texts differ by too much.
 */
function edits(a: string[], b: string[]): DiffPart[] | null {
    const most = Math.min(a.length + b.length, MOST_EDITS);
    const middle = most + 1;
    const furthest = new Int32Array(2 * most + 3);
    const rounds: Int32Array[] = [];

    for (let round = 0; round <= most; round++) {
        // Diagonals -round - 1 to round + 1, as the round before left them.
        rounds.push(furthest.slice(middle - round - 1, middle + round + 2));

        for (let diagonal = -round; diagonal <= round; diagonal += 2) {
            const down =
                diagonal === -round ||
                (diagonal !== round &&
                    furthest[middle + diagonal - 1] <
                        furthest[middle + diagonal + 1]);

            let x = down
                ? furthest[middle + diagonal + 1]
                : furthest[middle + diagonal - 1] + 1;

            while (
                x < a.length &&
                x - diagonal < b.length &&
                a[x] === b[x - diagonal]
            ) {
                x++;
            }

            furthest[middle + diagonal] = x;

            if (x >= a.length && x - diagonal >= b.length) {
                return wayBack(a, b, rounds);
            }
        }
    }

    return null;
}

function wayBack(a: string[], b: string[], rounds: Int32Array[]): DiffPart[] {
    const parts: DiffPart[] = [];
    let x = a.length;
    let y = b.length;

    for (let round = rounds.length - 1; round > 0; round--) {
        const furthest = (diagonal: number) =>
            rounds[round][diagonal + round + 1];
        const diagonal = x - y;
        const down =
            diagonal === -round ||
            (diagonal !== round &&
                furthest(diagonal - 1) < furthest(diagonal + 1));
        const previousX = furthest(down ? diagonal + 1 : diagonal - 1);
        const previousY = previousX - (down ? diagonal + 1 : diagonal - 1);

        while (x > previousX && y > previousY) {
            parts.push(same(a[--x]));
            y--;
        }

        parts.push(
            down
                ? { kind: 'added', text: b[previousY] }
                : { kind: 'removed', text: a[previousX] },
        );
        x = previousX;
        y = previousY;
    }

    while (x > 0) {
        parts.push(same(a[--x]));
    }

    return parts.reverse();
}

/**
 * Neighbours of one kind as one part, with what was removed before what was
 * added. A lone space between two changed words joins them, so a rewritten
 * phrase reads as one phrase and not as a checkerboard.
 */
function joined(words: DiffPart[]): DiffPart[] {
    const parts: DiffPart[] = [];
    let removed = '';
    let added = '';

    const flush = () => {
        if (removed !== '') {
            parts.push({ kind: 'removed', text: removed });
        }

        if (added !== '') {
            parts.push({ kind: 'added', text: added });
        }

        removed = '';
        added = '';
    };

    words.forEach((word, index) => {
        if (word.kind === 'removed') {
            removed += word.text;
        } else if (word.kind === 'added') {
            added += word.text;
        } else if (
            removed !== '' &&
            added !== '' &&
            /^[^\S\n]+$/.test(word.text) &&
            (words[index + 1]?.kind ?? 'same') !== 'same'
        ) {
            removed += word.text;
            added += word.text;
        } else {
            flush();

            const last = parts.at(-1);

            if (last?.kind === 'same') {
                last.text += word.text;
            } else if (word.text !== '') {
                parts.push({ ...word });
            }
        }
    });

    flush();

    return parts;
}

/** Characters of unchanged text left on each side of a change. */
const CONTEXT = 120;

/**
 * The parts with long unchanged stretches cut to what stands next to a
 * change, since the change is what somebody came to see.
 */
export function withoutLongStretches(parts: DiffPart[]): DiffPart[] {
    return parts.map((part, index) => {
        const head = index === 0 ? 0 : CONTEXT;
        const tail = index === parts.length - 1 ? 0 : CONTEXT;

        if (
            part.kind !== 'same' ||
            parts.length === 1 ||
            part.text.length <= head + tail + CONTEXT / 2
        ) {
            return part;
        }

        const before = part.text.slice(0, head).replace(/\S*$/, '');
        const after = part.text
            .slice(part.text.length - tail)
            .replace(/^\S*/, '');

        return same(`${before}…${tail === 0 ? '' : after}`);
    });
}
