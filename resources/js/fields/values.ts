import { booleanSetting } from '@/fields/support';
import { readBlocks } from '@/lib/blocks';
import type { FieldSpecJson } from '@/types/schema';

/**
 * The value of a field nothing has been entered in: unticked, no choice,
 * or no text.
 */
function emptyValue(field: FieldSpecJson): unknown {
    // A module's type, whose value only its own component understands.
    if (field.type.includes('.')) {
        return null;
    }

    switch (field.type) {
        case 'checkbox':
            return false;
        case 'checkboxes':
        case 'blocks':
            return [];
        case 'select':
        case 'file':
        case 'relation':
            return booleanSetting(field, 'multiple') ? [] : null;
        case 'radio':
        case 'number':
        case 'range':
        case 'datetime':
            return null;
        default:
            return '';
    }
}

/**
 * The value a new entry starts with: the field's `default` setting where
 * the type has one, otherwise the type's empty value.
 */
export function initialValue(field: FieldSpecJson): unknown {
    const fallback = field.settings.default;
    const empty = emptyValue(field);

    if (field.type.includes('.')) {
        return fallback ?? null;
    }

    if (field.type === 'checkbox') {
        return fallback === true;
    }

    return empty === '' && typeof fallback === 'string' ? fallback : empty;
}

function asList(stored: unknown): unknown {
    if (typeof stored !== 'string') {
        return stored;
    }

    return stored === '' ? [] : [stored];
}

/**
 * A stored value in the shape the field's input expects, for editing an
 * existing entry. A missing value is shown empty, so that saving doesn't fill
 * it with a default nobody chose.
 *
 * Some are stored differently from how their inputs speak:
 * - checkbox: stored `1` or `0`, the input wants `true` or `false`.
 * - datetime: stored `Y-m-d H:i:s` in UTC with no zone, which a browser
 *   would read as local time; date-only fields store `Y-m-d 00:00:00`,
 *   which would fail the `Y-m-d` check when saved unchanged.
 * - relation: one id stored before "several" was switched on is a lone
 *   number, and the input wants a list.
 * - checkboxes, select and file: a single text stored before the field
 *   allowed several becomes a list, and a list of one becomes its item once
 *   the field takes one. A longer list is left for the server to refuse.
 */
export function formValue(field: FieldSpecJson, stored: unknown): unknown {
    if (stored === null || stored === undefined) {
        return emptyValue(field);
    }

    switch (field.type) {
        case 'checkbox':
            return stored === true || stored === 1 || stored === '1';
        case 'datetime': {
            if (typeof stored !== 'string') {
                return null;
            }

            if (booleanSetting(field, 'date_only')) {
                return stored.slice(0, 10);
            }

            return /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(stored)
                ? `${stored.replace(' ', 'T')}Z`
                : stored;
        }
        case 'relation':
            return booleanSetting(field, 'multiple') &&
                typeof stored === 'number'
                ? [stored]
                : stored;
        case 'checkboxes':
            return asList(stored);
        // Text from when the field was rich text becomes one block.
        case 'blocks':
            return readBlocks(stored);
        case 'select':
        case 'file':
            if (booleanSetting(field, 'multiple')) {
                return asList(stored);
            }

            return Array.isArray(stored) && stored.length === 1
                ? stored[0]
                : stored;
        default:
            return stored;
    }
}
