import { describe, expect, it } from 'vite-plus/test';
import { tabAfterKey, tabFromHash, tabOf, tabsWithErrors } from './siteTabs';

describe('tabOf', () => {
    it('puts each error key on the tab that holds its field', () => {
        const tabs = {
            theme: 'look',
            logo: 'look',
            color: 'look',
            'business.phone': 'business',
            'business.links': 'business',
            'contact.page': 'business',
            'contact.email': 'business',
            routes: 'pages',
            'routes.0': 'pages',
            old_addresses: 'pages',
            menu: 'pages',
            'menu.0': 'pages',
            description: 'search',
            search: 'search',
            assistants: 'search',
            something: 'look',
        };

        for (const [key, tab] of Object.entries(tabs)) {
            expect(tabOf(key), key).toBe(tab);
        }
    });
});

describe('tabsWithErrors', () => {
    it('lists each tab once, in the order the tabs are shown', () => {
        expect(
            tabsWithErrors([
                'description',
                'routes.1',
                'contact.page',
                'routes.0',
                'logo',
            ]),
        ).toEqual(['look', 'business', 'pages', 'search']);
        expect(tabsWithErrors(['old_addresses', 'business.email'])).toEqual([
            'business',
            'pages',
        ]);
        expect(tabsWithErrors([])).toEqual([]);
    });
});

describe('the tab row', () => {
    it('opens the tab the address names', () => {
        expect(tabFromHash('#pages')).toBe('pages');
        expect(tabFromHash('#other')).toBeNull();
        expect(tabFromHash('')).toBeNull();
    });

    it('moves with the arrow keys and jumps with Home and End', () => {
        expect(tabAfterKey('look', 'ArrowRight')).toBe('business');
        expect(tabAfterKey('look', 'ArrowLeft')).toBe('search');
        expect(tabAfterKey('search', 'ArrowRight')).toBe('look');
        expect(tabAfterKey('pages', 'Home')).toBe('look');
        expect(tabAfterKey('pages', 'End')).toBe('search');
        expect(tabAfterKey('pages', 'Enter')).toBeNull();
    });
});
