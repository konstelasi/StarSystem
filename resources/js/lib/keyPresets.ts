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
