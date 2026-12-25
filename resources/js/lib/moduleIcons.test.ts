import { Puzzle } from '@lucide/vue';
import { describe, expect, it } from 'vite-plus/test';
import { moduleIcon } from './moduleIcons';

describe('moduleIcon', () => {
    it('has an icon of its own for every name a manifest may use', () => {
        const names = [
            'globe',
            'file-text',
            'layout-grid',
            'settings',
            'users',
            'shield-check',
            'images',
            'blocks',
            'activity',
        ];

        for (const name of names) {
            expect(moduleIcon(name)).toBeDefined();
            expect(moduleIcon(name)).not.toBe(Puzzle);
        }

        expect(moduleIcon('puzzle')).toBe(Puzzle);
    });

    it('gives the puzzle for a name it does not know', () => {
        expect(moduleIcon('rocket')).toBe(Puzzle);
        expect(moduleIcon('constructor')).toBe(Puzzle);
    });
});
