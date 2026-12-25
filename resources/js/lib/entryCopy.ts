import { formValue } from '@/fields/values';
import { duplicate, readBlocks } from '@/lib/blocks';
import type { FieldSpecJson } from '@/types/schema';

/**
 * What the new entry form starts with when it copies an entry. Its blocks get
 * ids of their own. `blockIds` goes with the save, to tell the server which
 * block of the original each one came from, by field key.
 */
export function copyValues(
    fields: FieldSpecJson[],
    stored: Record<string, unknown>,
): {
    values: Record<string, unknown>;
    blockIds: Record<string, Record<string, string>>;
} {
    const blockIds: Record<string, Record<string, string>> = {};
    const values = Object.fromEntries(
        fields.map((field) => {
            if (field.type !== 'blocks') {
                return [field.key, formValue(field, stored[field.key])];
            }

            const original = readBlocks(stored[field.key]);
            const copies = original.map(
                (_, index) => duplicate(original, index)[index + 1],
            );

            blockIds[field.key] = Object.fromEntries(
                copies.map((copy, index) => [copy.id, original[index].id]),
            );

            return [field.key, copies];
        }),
    );

    return { values, blockIds };
}
