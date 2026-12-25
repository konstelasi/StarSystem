import { describe, expect, it } from 'vite-plus/test';
import { pageChoices, pagesToChoose } from './sitePages';
import type { PageList } from './sitePages';

const list: PageList = {
    model_id: 3,
    complete: true,
    drafts: true,
    rows: [{ address: 'welcome', title: 'Welcome', published: true }],
};

const row = { path: '', model_id: 3, slug_field: 'slug' };

describe('pagesToChoose', () => {
    it('gives the pages while the row they came from stands', () => {
        expect(pagesToChoose(list, [row], [row])).toBe(list.rows);
    });

    it('leaves the address to be typed otherwise', () => {
        expect(pagesToChoose(null, [row], [row])).toBeNull();
        expect(
            pagesToChoose({ ...list, complete: false }, [row], [row]),
        ).toBeNull();
        expect(
            pagesToChoose(list, [row], [{ ...row, model_id: 4 }]),
        ).toBeNull();
        expect(
            pagesToChoose(list, [row], [{ ...row, slug_field: 'other' }]),
        ).toBeNull();
        expect(
            pagesToChoose(list, [row], [{ ...row, path: 'pages' }]),
        ).toBeNull();
    });
});

describe('pageChoices', () => {
    it('names each page with its address and marks a draft', () => {
        expect(
            pageChoices(
                [
                    { address: 'soon', title: 'Soon', published: false },
                    { address: 'bare', title: '', published: true },
                ],
                'soon',
                true,
            ),
        ).toEqual([
            { value: 'soon', label: 'Soon (soon) (draft)' },
            { value: 'bare', label: 'bare' },
        ]);
    });

    it('keeps a chosen address that no page has', () => {
        expect(pageChoices(list.rows, 'gone', true)).toEqual([
            { value: 'welcome', label: 'Welcome (welcome)' },
            { value: 'gone', label: 'gone (no page has this address)' },
        ]);
        expect(pageChoices(list.rows, '', true)).toHaveLength(1);
    });

    it('does not say there is no page when drafts are left out', () => {
        expect(pageChoices(list.rows, 'gone', false)[1]).toEqual({
            value: 'gone',
            label: 'gone (not online, or no page has it)',
        });
    });
});
