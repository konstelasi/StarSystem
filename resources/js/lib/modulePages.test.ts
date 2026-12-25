import { Puzzle } from '@lucide/vue';
import { describe, expect, it } from 'vite-plus/test';
import type { ModulePageNav, NavGroup } from '@/types';
import { mergeModulePages } from './modulePages';

const groups = (): NavGroup[] => [
    { label: 'Content', items: [{ title: 'Media', href: '/admin/files' }] },
    { label: 'Build', items: [{ title: 'Blog', href: '/admin/blog' }] },
    {
        label: 'Build',
        items: [
            { title: 'Models', href: '/admin/models' },
            { title: 'Modules', href: '/admin/modules', ownerOnly: true },
        ],
    },
];

const page = (changes: Partial<ModulePageNav> = {}): ModulePageNav => ({
    module: 'notes',
    key: 'list',
    title: 'Notes',
    icon: 'file-text',
    group: 'Build',
    href: '/admin/pages/notes/list',
    ...changes,
});

const titles = (merged: NavGroup[]) =>
    merged.map((group) => group.items.map((item) => item.title));

describe('mergeModulePages', () => {
    it("puts a page in core's group, above what only the owner sees", () => {
        expect(titles(mergeModulePages(groups(), [page()]))).toEqual([
            ['Media'],
            ['Blog'],
            ['Models', 'Notes', 'Modules'],
        ]);
    });

    it('keeps only the last owner items below a page', () => {
        const system: NavGroup = {
            label: 'System',
            items: [
                { title: 'Mail', href: '/admin/mail', ownerOnly: true },
                { title: 'Health', href: '/admin/health' },
                { title: 'Updates', href: '/admin/updates', ownerOnly: true },
            ],
        };

        expect(
            titles(mergeModulePages([system], [page({ group: 'System' })])),
        ).toEqual([['Mail', 'Health', 'Notes', 'Updates']]);
    });

    it('makes a group that is missing', () => {
        const merged = mergeModulePages(groups(), [page({ group: 'System' })]);

        expect(merged.at(-1)?.label).toBe('System');
        expect(titles(merged).at(-1)).toEqual(['Notes']);
    });

    it('draws the puzzle for an icon it does not know', () => {
        const merged = mergeModulePages(groups(), [
            page({ group: 'Content', icon: 'rocket' }),
        ]);

        expect(merged[0].items[1].icon).toBe(Puzzle);
    });

    it('leaves the groups as they were without pages', () => {
        expect(mergeModulePages(groups(), [])).toEqual(groups());
    });
});
