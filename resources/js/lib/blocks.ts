import { richTextLines } from '@/fields/display';
import { stringListSetting } from '@/fields/support';
import { initialValue } from '@/fields/values';
import type {
    Block,
    BlockFieldJson,
    BlockTypeJson,
    FieldSpecJson,
} from '@/types/schema';

/**
 * The list logic of a blocks field. Every function gives a new list and
 * leaves the one it was given as it is.
 */

/** Longest summary of a closed block. */
export const SUMMARY_MAX_LENGTH = 80;

const ID_LETTERS = 'abcdefghijklmnopqrstuvwxyz0123456789';

const WORD_TYPES = new Set(['text', 'textarea', 'rich_text']);

function isObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * The blocks of a stored value, read as the server reads them. Text from when
 * the field was rich text is one text block.
 *
 * A block with no id of its own gets one from its place, so reading a value
 * twice gives the same list and the form doesn't look changed. The server
 * gives it a real one when it saves.
 */
export function readBlocks(stored: unknown): Block[] {
    if (typeof stored === 'string') {
        return stored === ''
            ? []
            : [{ id: 'imported', type: 'text', data: { body: stored } }];
    }

    if (!Array.isArray(stored)) {
        return [];
    }

    const taken = new Set<string>();

    return stored
        .filter(
            (block): block is Record<string, unknown> & { type: string } =>
                isObject(block) &&
                typeof block.type === 'string' &&
                block.type !== '',
        )
        .map((block, index) => {
            let id = typeof block.id === 'string' ? block.id : '';

            if (id === '' || taken.has(id)) {
                id = `_${index}`;
            }

            taken.add(id);

            return {
                id,
                type: block.type,
                data: isObject(block.data) ? block.data : {},
                // An absent key stays absent, or an untouched form looks changed.
                ...(block.hidden === true ? { hidden: true as const } : {}),
            };
        });
}

function newId(taken: Block[]): string {
    const used = new Set(taken.map((block) => block.id));
    let id = '';

    do {
        id = Array.from(
            crypto.getRandomValues(new Uint8Array(8)),
            (byte) => ID_LETTERS[byte % ID_LETTERS.length],
        ).join('');
    } while (used.has(id));

    return id;
}

/** A value of one block as the field it is drawn and checked as. */
export function blockField(
    blockId: string,
    field: BlockFieldJson,
): FieldSpecJson {
    return {
        uuid: `${blockId}-${field.key}`,
        key: field.key,
        label: field.label,
        type: field.type,
        helper: field.helper ?? undefined,
        required: field.required,
        filterable: false,
        shown_in_list: false,
        layout_slot: null,
        settings: field.settings,
    };
}

/** An empty block of a type, ready to fill in. */
export function newBlock(type: BlockTypeJson, taken: Block[]): Block {
    const id = newId(taken);

    return {
        id,
        type: type.key,
        data: Object.fromEntries(
            type.fields.map((field) => [
                field.key,
                initialValue(blockField(id, field)),
            ]),
        ),
    };
}

/** A block AI help proposes, with the texts it wrote by value key. */
export type SuggestedBlock = { type: string; data: Record<string, string> };

/**
 * New blocks holding the proposed texts. They are made as added blocks are,
 * so ids and empty values come from one place.
 */
export function suggestedBlocks(
    suggested: SuggestedBlock[],
    types: BlockTypeJson[],
): Block[] {
    const blocks: Block[] = [];

    for (const { type, data } of suggested) {
        const known = types.find((other) => other.key === type);

        if (known !== undefined) {
            const block = newBlock(known, blocks);
            blocks.push({ ...block, data: { ...block.data, ...data } });
        }
    }

    return blocks;
}

/** Whether a required picture of a block is still to be chosen. */
export function needsPicture(block: Block, field: BlockFieldJson): boolean {
    return (
        field.type === 'file' &&
        field.required &&
        holdsPictures(blockField(block.id, field)) &&
        count(block.data[field.key]) === 0
    );
}

/** The list with the block at `from` moved to `to`. */
export function move(blocks: Block[], from: number, to: number): Block[] {
    const last = blocks.length - 1;

    if (from === to || from < 0 || from > last || to < 0 || to > last) {
        return blocks;
    }

    const moved = [...blocks];
    moved.splice(to, 0, ...moved.splice(from, 1));

    return moved;
}

/** The list with a copy of the block at `index` under it. */
export function duplicate(blocks: Block[], index: number): Block[] {
    const block = blocks[index];

    if (block === undefined) {
        return blocks;
    }

    const copy: Block = {
        id: newId(blocks),
        type: block.type,
        data: JSON.parse(JSON.stringify(block.data)) as Block['data'],
        ...(block.hidden ? { hidden: true as const } : {}),
    };

    return [...blocks.slice(0, index + 1), copy, ...blocks.slice(index + 1)];
}

/** The list with the block of this id hidden from visitors or shown again. */
export function setHidden(blocks: Block[], id: string, on: boolean): Block[] {
    return blocks.map((block) => {
        if (block.id !== id) {
            return block;
        }

        const { hidden: _, ...shown } = block;

        return on ? { ...shown, hidden: true } : shown;
    });
}

function count(value: unknown): number {
    const items = Array.isArray(value) ? value : [value];

    return items.filter((item) => typeof item === 'string' && item !== '')
        .length;
}

/** Anything but a list of picture types may hold other files. */
function holdsPictures(field: FieldSpecJson): boolean {
    const accept = stringListSetting(field, 'accept');

    return (
        accept.length > 0 && accept.every((item) => item.startsWith('image/'))
    );
}

/**
 * What a closed block holds, in a few words: its first text, else how many
 * pictures or files it has.
 */
export function summary(block: Block, type: BlockTypeJson | undefined): string {
    for (const field of type?.fields ?? []) {
        const value = block.data[field.key];

        if (!WORD_TYPES.has(field.type) || typeof value !== 'string') {
            continue;
        }

        const words = (
            field.type === 'rich_text' ? richTextLines(value) : value
        )
            .replace(/\s+/g, ' ')
            .trim();

        if (words !== '') {
            return words.length > SUMMARY_MAX_LENGTH
                ? `${words.slice(0, SUMMARY_MAX_LENGTH - 1).trimEnd()}…`
                : words;
        }
    }

    let files = 0;
    let pictures = true;

    for (const field of type?.fields ?? []) {
        if (field.type !== 'file') {
            continue;
        }

        const held = count(block.data[field.key]);

        files += held;

        if (held > 0 && !holdsPictures(blockField(block.id, field))) {
            pictures = false;
        }
    }

    if (files === 0) {
        return '';
    }

    const noun = pictures ? 'picture' : 'file';

    return `${files} ${noun}${files === 1 ? '' : 's'}`;
}
