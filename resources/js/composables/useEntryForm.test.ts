import { expect, test, vi } from 'vite-plus/test';
import { useEntryForm } from '@/composables/useEntryForm';
import type { ModelSchemaJson } from '@/types/schema';

const visit = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));
vi.mock('@/composables/useLeaveGuard', () => ({ useLeaveGuard: () => {} }));

const schema = {
    version: 1,
    model: { slug: 'articles', label: 'Articles' },
    layout: [],
    fields: [{ key: 'website', type: 'url', settings: {} }],
} as unknown as ModelSchemaJson;

test('a refused save keeps what was typed and shows why', () => {
    const { values, errors, updateValue, submit } = useEntryForm(schema);

    updateValue('website', 'not an address');
    submit('/entries', 'post');

    const options = visit.mock.calls[0][1];

    expect(options.preserveState).toBe('errors');

    options.onError({ 'fields.website': 'Enter a full address.' });

    expect(values.value.website).toBe('not an address');
    expect(errors.value).toEqual({ website: 'Enter a full address.' });
});
