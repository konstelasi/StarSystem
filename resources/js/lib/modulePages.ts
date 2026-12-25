import { moduleIcon } from '@/lib/moduleIcons';
import type { ModulePageNav, NavGroup, NavItem } from '@/types';

/**
 * Adds the pages of modules to the sidebar, each in the group it names. The
 * server has already left out what the account can't open.
 */
export function mergeModulePages(
    groups: NavGroup[],
    pages: ModulePageNav[],
): NavGroup[] {
    const merged = groups.map((group) => ({
        ...group,
        items: [...group.items],
    }));

    for (const page of pages) {
        // A model's own group may carry the same name as one of core's. It
        // sits after Content and before the rest.
        const named = (group: NavGroup) => group.label === page.group;
        let group =
            page.group === 'Content'
                ? merged.find(named)
                : merged.findLast(named);

        if (!group) {
            group = { label: page.group, items: [] };
            merged.push(group);
        }

        const item: NavItem = {
            title: page.title,
            href: page.href,
            icon: moduleIcon(page.icon),
        };

        // What only the install owner sees stays at the end of its group, but
        // such an item higher up doesn't pull the page up with it.
        const last = group.items.findLastIndex((other) => !other.ownerOnly);
        group.items.splice(last + 1, 0, item);
    }

    return merged;
}
