import { isEmpty, richTextLines, valueText } from '@/fields/display';
import type { CellNames } from '@/fields/display';
import { booleanSetting } from '@/fields/support';
import { diffText, withoutLongStretches } from '@/lib/textDiff';
import type { DiffPart } from '@/lib/textDiff';
import type { FieldSpecJson, LinkLabel } from '@/types/schema';

/** An entry's stored values, by field key. */
export type EntryValues = Record<string, unknown>;

/** What the server sends to name the files and entries that values point at. */
export type EntryNames = {
    files: Record<string, string>;
    links: Record<string, Record<string, LinkLabel>>;
};

export type FieldChange = { field: FieldSpecJson } & (
    | { kind: 'text'; parts: DiffPart[]; formattingOnly: boolean }
    | { kind: 'list'; removed: string[]; added: string[] }
    | { kind: 'value'; before: string; after: string }
);

const TEXT_TYPES = new Set(['text', 'textarea', 'rich_text', 'code', 'hidden']);

/** Every field whose value differs, in the order of the model. */
export function entryChanges(
    fields: FieldSpecJson[],
    before: EntryValues,
    after: EntryValues,
    names: EntryNames,
): FieldChange[] {
    return fields
        .filter((field) => !sameValue(before[field.key], after[field.key]))
        .map((field) =>
            fieldChange(field, before[field.key], after[field.key], {
                files: names.files,
                links: names.links[field.key],
            }),
        );
}

function fieldChange(
    field: FieldSpecJson,
    before: unknown,
    after: unknown,
    names: CellNames,
): FieldChange {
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

    return field.type === 'rich_text'
        ? richTextLines(String(value))
        : String(value);
}

function asList(value: unknown): string[] {
    return isEmpty(value)
        ? []
        : (Array.isArray(value) ? value : [value]).map(String);
}
