import { describe, expect, test } from 'vite-plus/test';
import { firstChoice, shown } from '@/lib/publicAccess';
import type { PublicAccessModel } from '@/lib/publicAccess';

const model = (with_: Partial<PublicAccessModel> = {}): PublicAccessModel => ({
    id: 1,
    label: 'Posts',
    public: false,
    published_field: null,
    problem: null,
    fields: ['Title'],
    checkboxes: [
        { uuid: 'a', label: 'Featured', problem: 'Not filterable.' },
        { uuid: 'b', label: 'Published', problem: null },
    ],
    may_open: true,
    ...with_,
});

describe('firstChoice', () => {
    test('starts a private model on the first checkbox that can be used', () => {
        expect(firstChoice(model())).toBe('b');
    });

    test('starts on none when no checkbox can be used', () => {
        expect(firstChoice(model({ checkboxes: [] }))).toBeNull();
    });

    test('keeps what a public model has, none included', () => {
        expect(firstChoice(model({ public: true, published_field: 'b' }))).toBe(
            'b',
        );
        expect(firstChoice(model({ public: true }))).toBeNull();
    });
});

describe('shown', () => {
    test('names the checkbox, or says that every entry is shown', () => {
        expect(shown(model({ public: true, published_field: 'b' }))).toBe(
            'Entries with Published ticked are shown',
        );
        expect(shown(model({ public: true }))).toBe('Every entry is shown');
    });
});
