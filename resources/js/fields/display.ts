import {
    asNumber,
    asStringList,
    booleanSetting,
    optionsSourceSetting,
    staticOptions,
} from '@/fields/support';
import { formValue } from '@/fields/values';
import { readBlocks } from '@/lib/blocks';
import type {
    Block,
    BlockTypeJson,
    FieldSpecJson,
    LinkLabel,
} from '@/types/schema';

/** Longest text a list cell shows before cutting it with "…". */
export const CELL_MAX_LENGTH = 80;

/** What a list cell shows for a value that was never filled in. */
export const EMPTY_CELL = 'None';

/**
 * Most linked entries a list cell names. The server names no more than this
 * for a cell (EntryLinks::PER_CELL), so change both together.
 */
export const CELL_LINKS = 5;

type CellOptions = {
    /** For tests: a fixed language and time zone instead of the browser's. */
    locale?: string;
    timeZone?: string;
};

/**
 * What the server sends for a row to name what its values point at.
 * `files` maps file uuids to their names, `links` maps linked entry ids
 * to how they read.
 */
export type CellNames = {
    files?: Record<string, string>;
    links?: Record<string, LinkLabel>;
    /** What a module's field type shows for this value. */
    text?: string;
    /** What describes the blocks of a blocks field, to name them. */
    blockTypes?: BlockTypeJson[];
};

/**
 * A stored value as one short line of text for the entries list: a
 * checkbox as Yes or No, a date in the reader's own time, an option by its
 * label, a file by its name, a linked entry by the text that names it,
 * rich text without its tags.
 */
export function cellText(
    field: FieldSpecJson,
    value: unknown,
    names: CellNames = {},
    options: CellOptions = {},
): string {
    if (isEmpty(value)) {
        return EMPTY_CELL;
    }

    // A list only says how much a page holds.
    if (field.type === 'blocks') {
        const count = readBlocks(value).length;

        return `${count} block${count === 1 ? '' : 's'}`;
    }

    return truncate(format(field, value, names, options, CELL_LINKS));
}

/**
 * The same words without cutting them and with every link named, for places
 * that compare two values. Empty when there is no value.
 */
export function valueText(
    field: FieldSpecJson,
    value: unknown,
    names: CellNames = {},
    options: CellOptions = {},
): string {
    return isEmpty(value)
        ? ''
        : format(field, value, names, options, Number.POSITIVE_INFINITY);
}

function format(
    field: FieldSpecJson,
    value: unknown,
    names: CellNames,
    { locale, timeZone }: CellOptions,
    mostLinks: number,
): string {
    // Without its module a value shows what plain parts it has.
    if (field.type.includes('.')) {
        return names.text ?? plainParts(value).join(', ');
    }

    switch (field.type) {
        case 'checkbox':
            return formValue(field, value) === true ? 'Yes' : 'No';

        case 'datetime': {
            const local = formValue(field, value);

            if (typeof local !== 'string' || local === '') {
                return String(value);
            }

            if (booleanSetting(field, 'date_only')) {
                // Built from the parts, so no time zone shifts the day.
                const [year, month, day] = local.split('-').map(Number);

                return new Date(year, month - 1, day).toLocaleDateString(
                    locale,
                );
            }

            const date = new Date(local);

            return Number.isNaN(date.getTime())
                ? String(value)
                : date.toLocaleString(locale, { timeZone });
        }

        case 'select':
        case 'radio':
        case 'checkboxes': {
            const labels = new Map(
                staticOptions(optionsSourceSetting(field)).map((option) => [
                    option.value,
                    option.label,
                ]),
            );

            return asStringList(value)
                .map((item) => labels.get(item) ?? item)
                .join(', ');
        }

        case 'file':
            return asStringList(value)
                .map(
                    (uuid) =>
                        names.files?.[uuid.toLowerCase()] ?? 'Missing file',
                )
                .join(', ');

        case 'relation': {
            const ids = linkIds(value);
            const named = ids
                .slice(0, mostLinks)
                .map((id) => names.links?.[String(id)]?.label ?? `Entry ${id}`);
            const more = ids.length - named.length;

            return more > 0
                ? `${named.join(', ')} +${more} more`
                : named.join(', ');
        }

        case 'rich_text':
            return plainText(String(value));

        // Each block on its own line, so a comparison shows which changed.
        case 'blocks':
            return readBlocks(value)
                .map((block) => blockLine(block, names))
                .join('\n');

        default:
            return Array.isArray(value)
                ? value.map(String).join(', ')
                : String(value).replace(/\s+/g, ' ').trim();
    }
}

/**
 * A block as its type's label and what it holds, in the order the type lists
 * its values. A block of an unknown type shows its key and whatever plain
 * parts it has.
 */
function blockLine(block: Block, names: CellNames): string {
    const type = names.blockTypes?.find((found) => found.key === block.type);
    const words =
        type === undefined
            ? plainParts(block.data)
            : type.fields
                  .filter((field) => !isEmpty(block.data[field.key]))
                  .map((field) => {
                      const value = block.data[field.key];

                      if (field.type === 'file') {
                          return asStringList(value)
                              .map(
                                  (uuid) =>
                                      names.files?.[uuid.toLowerCase()] ??
                                      'Missing file',
                              )
                              .join(', ');
                      }

                      return field.type === 'rich_text'
                          ? plainText(String(value))
                          : String(value).replace(/\s+/g, ' ').trim();
                  });
    const label = type?.label ?? block.type;

    return words.length > 0 ? `${label}: ${words.join(', ')}` : label;
}

/** The texts and numbers in a value of any shape, in order. */
function plainParts(value: unknown): string[] {
    if (typeof value === 'object' && value !== null) {
        return Object.values(value).flatMap(plainParts);
    }

    return isEmpty(value) ? [] : [String(value as string | number | boolean)];
}

/** The entry ids a relation holds, whether stored as one id or a list. */
function linkIds(value: unknown): number[] {
    const found = (Array.isArray(value) ? value : [value])
        .map(asNumber)
        .filter(
            (id): id is number => id !== null && Number.isInteger(id) && id > 0,
        );

    return [...new Set(found)];
}

export function isEmpty(value: unknown): boolean {
    return (
        value === null ||
        value === undefined ||
        value === '' ||
        (Array.isArray(value) && value.length === 0)
    );
}

const ENTITIES: Record<string, string> = {
    '&amp;': '&',
    '&lt;': '<',
    '&gt;': '>',
    '&quot;': '"',
    '&#39;': "'",
    '&nbsp;': ' ',
};

/**
 * Rich text's words without its markup. Only for display: the result is
 * still rendered as text, never as HTML.
 */
function plainText(html: string): string {
    return richTextLines(html).replace(/\s+/g, ' ').trim();
}

/** The same words, with each paragraph, heading and list item on its line. */
export function richTextLines(html: string): string {
    return html
        .replace(/\s+/g, ' ')
        .replace(/<(br|\/p|\/li|\/h\d|\/blockquote)\s*\/?>/gi, '\n')
        .replace(/<[^>]*>/g, '')
        .replace(/&(amp|lt|gt|quot|#39|nbsp);/g, (entity) => ENTITIES[entity])
        .replace(/ *\n\s*/g, '\n')
        .trim();
}

function truncate(text: string): string {
    return text.length > CELL_MAX_LENGTH
        ? `${text.slice(0, CELL_MAX_LENGTH - 1).trimEnd()}…`
        : text;
}
