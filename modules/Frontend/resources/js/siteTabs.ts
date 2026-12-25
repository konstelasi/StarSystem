/**
 * The Website page's four tabs. They are one form with one Save, so a
 * refused save has to be traced back to the tab that holds the field.
 */

export const TABS = ['look', 'business', 'pages', 'search'] as const;

export type TabName = (typeof TABS)[number];

export const TAB_TITLES: Record<TabName, string> = {
    look: 'Look',
    business: 'Business and contact',
    pages: 'Pages and menu',
    search: 'Search and AI',
};

/** The tab holding the field an error key names. The key may be nested. */
export function tabOf(key: string): TabName {
    const field = key.split('.')[0];

    if (field === 'business' || field === 'contact') {
        return 'business';
    }

    if (['routes', 'menu', 'old_addresses'].includes(field)) {
        return 'pages';
    }

    if (['description', 'search', 'assistants'].includes(field)) {
        return 'search';
    }

    return 'look';
}

/** The tabs that hold a refused field, in the order the tabs are shown. */
export function tabsWithErrors(keys: string[]): TabName[] {
    const refused = new Set(keys.map(tabOf));

    return TABS.filter((tab) => refused.has(tab));
}

/** The tab an address such as "#pages" opens, or null for none. */
export function tabFromHash(hash: string): TabName | null {
    return TABS.find((tab) => hash === `#${tab}`) ?? null;
}

/** The tab a key press on the tab row moves to, or null for other keys. */
export function tabAfterKey(current: TabName, key: string): TabName | null {
    const at = TABS.indexOf(current);

    switch (key) {
        case 'ArrowRight':
            return TABS[(at + 1) % TABS.length];
        case 'ArrowLeft':
            return TABS[(at + TABS.length - 1) % TABS.length];
        case 'Home':
            return TABS[0];
        case 'End':
            return TABS[TABS.length - 1];
        default:
            return null;
    }
}
