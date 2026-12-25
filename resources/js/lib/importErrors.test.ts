import { describe, expect, test } from 'vite-plus/test';
import { errorsFor, otherError } from '@/lib/importErrors';

describe('errorsFor', () => {
    const errors = {
        'types.1.slug': 'Bad slug.',
        'types.1.label': 'Too long.',
    };

    test('finds a kind of content by its place in the list that was sent', () => {
        expect(errorsFor(errors, ['post', 'product'], 'product')).toEqual({
            slug: 'Bad slug.',
            label: 'Too long.',
        });
        expect(errorsFor(errors, ['post', 'product'], 'post')).toEqual({});
    });

    test('has nothing for a kind that was not sent', () => {
        expect(errorsFor(errors, ['post'], 'page')).toEqual({});
    });
});

describe('otherError', () => {
    test('is the first error with no box of its own', () => {
        expect(
            otherError({
                'types.0.slug': 'Bad slug.',
                import: 'Choose something.',
            }),
        ).toBe('Choose something.');
        expect(otherError({ 'types.0.type': 'Missing.' })).toBe('Missing.');
    });

    test('is nothing when every error stands beside its box', () => {
        expect(otherError({ 'types.0.label': 'Too long.' })).toBeUndefined();
    });
});
