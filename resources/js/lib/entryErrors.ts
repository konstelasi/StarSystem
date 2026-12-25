import type { Block, FieldSpecJson, ModelSchemaJson } from '@/types/schema';

/** Where a field sits in the form: inside which block's slot, if any. */
export type FieldPlace = {
    field: FieldSpecJson;
    blockId: string | null;
    slotId: string | null;
};

/**
 * Every field in the order the entry form shows them: fields outside any
 * block first, then each block's slots in turn.
 */
export function fieldsInFormOrder(schema: ModelSchemaJson): FieldPlace[] {
    const places: FieldPlace[] = schema.fields
        .filter((field) => field.layout_slot === null)
        .map((field) => ({ field, blockId: null, slotId: null }));

    for (const block of schema.layout) {
        for (const slot of block.slots) {
            for (const field of schema.fields) {
                if (field.layout_slot === slot.id) {
                    places.push({ field, blockId: block.id, slotId: slot.id });
                }
            }
        }
    }

    return places;
}

/**
 * The first field, in form order, that the server reported an error for,
 * so the form can open its tab and focus it.
 */
export function firstError(
    schema: ModelSchemaJson,
    errors: Record<string, string>,
): FieldPlace | null {
    return (
        fieldsInFormOrder(schema).find(
            (place) => errors[place.field.key] !== undefined,
        ) ?? null
    );
}

/** How many errors each slot holds, for marking tabs. */
export function errorsPerSlot(
    schema: ModelSchemaJson,
    errors: Record<string, string>,
): Record<string, number> {
    const counts: Record<string, number> = {};

    for (const place of fieldsInFormOrder(schema)) {
        if (place.slotId !== null && errors[place.field.key] !== undefined) {
            counts[place.slotId] = (counts[place.slotId] ?? 0) + 1;
        }
    }

    return counts;
}

/**
 * What the server said about blocks, which it names by their place, with each
 * place turned into the id of the block in `blocks`, the list that was sent. A
 * message then stays with its block when the list changes.
 */
export function insideById(
    inside: Record<string, string>,
    blocks: Block[],
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(inside).flatMap(([path, message]) => {
            const [place, ...rest] = path.split('.');
            const block = blocks[Number(place)];

            return block === undefined
                ? []
                : [[[block.id, ...rest].join('.'), message]];
        }),
    );
}

/**
 * Splits the server's refusal into messages the fields can show, keyed by
 * field key, and one for the whole form. An item of a list, such as
 * `fields.photos.0`, is shown on its field.
 *
 * `inside` holds what was said about a part of a field, by field key and then
 * the rest of the name, such as `1.data.title` for a value of a block.
 */
export function sortErrors(
    schema: ModelSchemaJson,
    serverErrors: Record<string, string>,
): {
    fields: Record<string, string>;
    inside: Record<string, Record<string, string>>;
    form: string | null;
} {
    const keys = new Set(schema.fields.map((field) => field.key));
    const fields: Record<string, string> = {};
    const inside: Record<string, Record<string, string>> = {};
    let form: string | null = null;

    for (const [name, message] of Object.entries(serverErrors)) {
        const [prefix, key, ...rest] = name.split('.');

        if (prefix !== 'fields' || !keys.has(key)) {
            form ??= message;

            continue;
        }

        fields[key] ??= message;

        if (rest.length > 0) {
            (inside[key] ??= {})[rest.join('.')] = message;
        }
    }

    return { fields, inside, form };
}
