import type { ModelAbilityRow, ModelChoice } from '@/types/roles';

/** Sets of permissions to start a key from. Every box can still be changed. */
export const keyPresets = [
    {
        id: 'read-published',
        label: 'Read published entries',
        abilities: ['entries.view_published'],
    },
    {
        id: 'read-all',
        label: 'Read everything, drafts too',
        abilities: ['entries.view'],
    },
    {
        id: 'write-drafts',
        label: 'Write drafts',
        abilities: ['entries.view', 'entries.create', 'entries.update_own'],
    },
    {
        id: 'manage',
        label: 'Manage content',
        abilities: [
            'entries.view',
            'entries.create',
            'entries.update',
            'entries.trash',
            'entries.restore',
            'entries.publish',
        ],
    },
];

/**
 * What a set gives on one model, without what this person can't give. Where
 * they hold only the narrower form of a permission, the set gives that.
 */
export function presetFor(
    preset: string,
    model: ModelChoice,
    rows: ModelAbilityRow[],
): string[] {
    const wanted = keyPresets.find((set) => set.id === preset)?.abilities ?? [];

    return wanted
        .map((key) => {
            const own = rows.find((row) => row.key === key)?.own;

            return model.held.includes(key) ? key : (own?.key ?? key);
        })
        .filter((key) => model.held.includes(key));
}
