import {
    blockWords,
    isEmpty,
    richTextLines,
    valueText,
} from '@/fields/display';
import type { CellNames } from '@/fields/display';
import { booleanSetting } from '@/fields/support';
import { blockField, readBlocks } from '@/lib/blocks';
import { diffText, withoutLongStretches } from '@/lib/textDiff';
import type { DiffPart } from '@/lib/textDiff';
import type {
    Block,
    BlockTypeJson,
    FieldSpecJson,
    LinkLabel,
} from '@/types/schema';

/** An entry's stored values, by field key. */
export type EntryValues = Record<string, unknown>;

/** What the server sends to name the files and entries that values point at. */
export type EntryNames = {
    files: Record<string, string>;
    links: Record<string, Record<string, LinkLabel>>;
    blockTypes?: BlockTypeJson[];
};

export type FieldChange = { field: FieldSpecJson } & (
    | { kind: 'text'; parts: DiffPart[]; formattingOnly: boolean }
    | { kind: 'list'; removed: string[]; added: string[] }
    | { kind: 'value'; before: string; after: string }
    | { kind: 'blocks'; blocks: BlockChange[] }
);

/** What happened to one block of a blocks field. Places count from 1. */
export type BlockChange = { id: string; label: string } & (
    | { kind: 'added'; words: string; hidden: boolean }
    | { kind: 'removed'; words: string }
    | {
          kind: 'changed';
          /** Whether visitors stopped or started seeing it, else null. */
          visibility: 'hidden' | 'shown' | null;
          /** Both are null when the block didn't move. */
          from: number | null;
          to: number | null;
          values: FieldChange[];
          /** Nothing describes its type, so its values can't be shown. */
          contentsChanged: boolean;
      }
);

const TEXT_TYPES = new Set(['text', 'textarea', 'rich_text', 'code', 'hidden']);

/** Every field whose value differs, in the order of the model. */
export function entryChanges(
    fields: FieldSpecJson[],
    before: EntryValues,
    after: EntryValues,
    names: EntryNames,
): FieldChange[] {
    return (
        fields
            .filter((field) => !sameValue(before[field.key], after[field.key]))
            .map((field) =>
                fieldChange(field, before[field.key], after[field.key], {
                    files: names.files,
                    links: names.links[field.key],
                    blockTypes: names.blockTypes,
                }),
            )
            // One list of blocks can be stored in two ways, such as an old text
            // and the list it was first saved as.
            .filter(
                (change) =>
                    change.kind !== 'blocks' || change.blocks.length > 0,
            )
    );
}

function fieldChange(
    field: FieldSpecJson,
    before: unknown,
    after: unknown,
    names: CellNames,
): FieldChange {
    if (field.type === 'blocks') {
        return {
            field,
            kind: 'blocks',
            blocks: blockChanges(before, after, names),
        };
    }

    if (TEXT_TYPES.has(field.type)) {
        const parts = diffText(asText(field, before), asText(field, after));

        return {
            field,
            kind: 'text',
            parts: withoutLongStretches(parts),
            formattingOnly: parts.every((part) => part.kind === 'same'),
        };
    }

    if (field.type === 'checkboxes' || booleanSetting(field, 'multiple')) {
        const [was, is] = [asList(before), asList(after)];
        const name = (item: string) => valueText(field, [item], names);

        return {
            field,
            kind: 'list',
            removed: was.filter((item) => !is.includes(item)).map(name),
            added: is.filter((item) => !was.includes(item)).map(name),
        };
    }

    return {
        field,
        kind: 'value',
        before: valueText(field, before, names),
        after: valueText(field, after, names),
    };
}

/**
 * The blocks that were added, removed, moved or changed, in the order of the
 * new list, with a removed one about where it stood. Blocks are matched by
 * their id, and one that changed its type under an id is another block.
 */
function blockChanges(
    before: unknown,
    after: unknown,
    names: CellNames,
): BlockChange[] {
    const [was, is] = [readBlocks(before), readBlocks(after)];
    const key = (block: Block) => JSON.stringify([block.id, block.type]);
    const held = new Map(was.map((block, old) => [key(block), old]));
    const typeOf = (block: Block) =>
        names.blockTypes?.find((type) => type.key === block.type);
    const named = (block: Block) => ({
        id: block.id,
        label: typeOf(block)?.label ?? block.type,
    });
    const words = (block: Block) => {
        const type = typeOf(block);

        return type === undefined
            ? ''
            : blockWords(block, type, names).join(', ');
    };

    // The blocks both sides hold, in the new order.
    const both = is.flatMap((block, now) => {
        const old = held.get(key(block));

        return old === undefined ? [] : [{ old, now }];
    });
    const moved = movedBlocks(both);

    const rows: (BlockChange | null)[] = is.map((block, now) => {
        const old = held.get(key(block));

        if (old === undefined) {
            return {
                ...named(block),
                kind: 'added',
                words: words(block),
                hidden: block.hidden === true,
            };
        }

        const visibility =
            block.hidden === was[old].hidden
                ? null
                : block.hidden
                  ? 'hidden'
                  : 'shown';
        const oldData = was[old].data;
        const type = typeOf(block);
        const values = (type?.fields ?? [])
            .filter(
                (field) =>
                    !sameValue(oldData[field.key], block.data[field.key]),
            )
            .map((field) =>
                fieldChange(
                    blockField(block.id, field),
                    oldData[field.key],
                    block.data[field.key],
                    names,
                ),
            );
        const contentsChanged =
            type === undefined && !sameValue(oldData, block.data);

        if (
            !moved.has(now) &&
            visibility === null &&
            values.length === 0 &&
            !contentsChanged
        ) {
            return null;
        }

        return {
            ...named(block),
            kind: 'changed',
            from: moved.has(now) ? old + 1 : null,
            to: moved.has(now) ? now + 1 : null,
            visibility,
            values,
            contentsChanged,
        };
    });

    const stays = new Set(both.map(({ old }) => old));

    was.forEach((block, old) => {
        if (!stays.has(old)) {
            rows.splice(Math.min(old, rows.length), 0, {
                ...named(block),
                kind: 'removed',
                words: words(block),
            });
        }
    });

    return rows.filter((row) => row !== null);
}

/**
 * Which blocks to call moved, by their new place. The longest run that kept
 * its order stayed where it was, so taking out the first block doesn't move
 * the others. Of two runs of one length, the one with more blocks still in
 * the same place stays.
 */
function movedBlocks(both: { old: number; now: number }[]): Set<number> {
    // A block adds enough to outweigh every bonus for an unchanged place.
    const step = both.length + 1;
    const runs: { score: number; places: number[] }[] = [];
    let longest: (typeof runs)[number] = { score: 0, places: [] };

    both.forEach(({ old, now }, index) => {
        let start: (typeof runs)[number] = { score: 0, places: [] };

        for (let earlier = 0; earlier < index; earlier++) {
            if (both[earlier].old < old && runs[earlier].score > start.score) {
                start = runs[earlier];
            }
        }

        runs.push({
            score: start.score + step + (old === now ? 1 : 0),
            places: [...start.places, now],
        });

        if (runs[index].score > longest.score) {
            longest = runs[index];
        }
    });

    const stayed = new Set(longest.places);
    const oldOrder = both.map(({ old }) => old).sort((a, b) => a - b);

    return new Set(
        both
            // Its place among the blocks both sides hold has to differ too.
            .filter(
                ({ old, now }, index) =>
                    !stayed.has(now) && oldOrder[index] !== old,
            )
            .map(({ now }) => now),
    );
}

/**
 * The keys of an object in one order, since a database has its own. A value
 * nobody filled in is left out, so it is the same as one the block type didn't
 * have yet.
 */
function ordered(_key: string, value: unknown): unknown {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
        ? Object.fromEntries(
              Object.entries(value)
                  .filter(([, item]) => !isEmpty(item))
                  .sort(([a], [b]) => (a < b ? -1 : 1)),
          )
        : value;
}

/**
 * Whether two stored values are the same. An empty text or list is the same
 * as no value, and a number is the same whether it is stored as text or not.
 */
export function sameValue(a: unknown, b: unknown): boolean {
    const plain = (value: unknown) =>
        JSON.stringify(
            isEmpty(value)
                ? null
                : typeof value === 'number'
                  ? String(value)
                  : value,
            ordered,
        );

    return plain(a) === plain(b);
}

function asText(field: FieldSpecJson, value: unknown): string {
    if (isEmpty(value)) {
        return '';
    }

    if (typeof value === 'object') {
        return Array.isArray(value)
            ? value.map(String).join(', ')
            : JSON.stringify(value);
    }

    // Objects were handled above, so this is a single plain value.
    const text = String(value as string | number | boolean);

    return field.type === 'rich_text' ? richTextLines(text) : text;
}

function asList(value: unknown): string[] {
    return isEmpty(value)
        ? []
        : (Array.isArray(value) ? value : [value]).map(String);
}
