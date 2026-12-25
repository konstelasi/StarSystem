import { expect, test, vi } from 'vite-plus/test';
import { nextTick } from 'vue';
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

test('the inputs are on again by the time a refusal is shown', () => {
    visit.mockClear();
    const { processing, submit } = useEntryForm(schema);

    submit('/entries', 'post');
    expect(processing.value).toBe(true);

    visit.mock.calls[0][1].onError({ 'fields.website': 'Fill this in.' });
    expect(processing.value).toBe(false);
});

const shop = {
    ...schema,
    fields: [
        { uuid: 'a', key: 'title', type: 'text', settings: {} },
        { uuid: 'b', key: 'slug', type: 'text', settings: { fill_from: 'a' } },
    ],
} as unknown as ModelSchemaJson;

test('an address follows the title until somebody changes it', () => {
    const { values, updateValue } = useEntryForm(shop);

    updateValue('title', 'Roti');
    updateValue('title', 'Roti sobek');
    expect(values.value.slug).toBe('roti-sobek');

    updateValue('slug', 'bread');
    updateValue('title', 'Roti tawar');
    expect(values.value.slug).toBe('bread');

    updateValue('slug', '');
    updateValue('title', 'Roti manis');
    expect(values.value.slug).toBe('roti-manis');
});

test('an address that is stored never follows a new title', () => {
    const stored = { title: 'Roti', slug: 'roti' };
    const { values, updateValue, takeTheirs } = useEntryForm(shop, stored, 1);

    updateValue('title', 'Bread');
    expect(values.value.slug).toBe('roti');

    takeTheirs({ title: 'Roti' }, 2);
    updateValue('title', 'Roti sobek');
    expect(values.value.slug).toBe('roti-sobek');

    // Saved with that address, which others may use from now on.
    takeTheirs({ title: 'Roti sobek', slug: 'roti-sobek' }, 3);
    updateValue('title', 'Bread');
    expect(values.value.slug).toBe('roti-sobek');
});

const article = {
    ...schema,
    fields: ['title', 'body'].map((key) => ({
        key,
        type: 'text',
        settings: {},
    })),
} as unknown as ModelSchemaJson;

/** An entry opened at version 1, with its title changed and the save refused. */
function refused() {
    visit.mockClear();

    const form = useEntryForm(article, { title: 'One', body: 'First' }, 1);

    form.updateValue('title', 'Mine');
    form.submit('/entries/1', 'put');
    visit.mock.calls[0][1].onError({ version: 'Somebody else saved it.' });

    return form;
}

test('a page that stays open hears of a save after it has the new entry', async () => {
    visit.mockClear();

    const { submit } = useEntryForm(article, { title: 'One' }, 1);
    const saved = vi.fn();

    submit('/entries/1', 'put', saved);

    const options = visit.mock.calls[0][1];

    expect(options.preserveState).toBe(true);

    options.onSuccess();
    expect(saved).not.toHaveBeenCalled();

    await nextTick();
    expect(saved).toHaveBeenCalledOnce();
});

const theirs = { title: 'Theirs', body: 'Second' };

test('a save from an older version waits for a choice', () => {
    const { values, formError, conflict, changed } = refused();

    expect(visit.mock.calls[0][1].data.version).toBe(1);
    expect(conflict.value).toBe(true);
    expect(formError.value).toBe(null);
    expect(changed.value).toEqual(['title']);
    expect(values.value).toEqual({ title: 'Mine', body: 'First' });
});

test('keeping mine takes the newer value of the fields I left alone', () => {
    const { values, conflict, changed, keepMine, submit } = refused();

    keepMine(theirs, 2);

    expect(values.value).toEqual({ title: 'Mine', body: 'Second' });
    expect(conflict.value).toBe(false);
    expect(changed.value).toEqual(['title']);

    submit('/entries/1', 'put');

    expect(visit.mock.calls[1][1].data).toEqual({
        fields: { title: 'Mine', body: 'Second' },
        version: 2,
    });
});

test('loading theirs drops what I typed', () => {
    const { values, conflict, dirty, takeTheirs } = refused();

    takeTheirs(theirs, 2);

    expect(values.value).toEqual(theirs);
    expect(conflict.value).toBe(false);
    expect(dirty.value).toBe(false);
});

test('what was said about a block follows it when another is put first', () => {
    visit.mockClear();
    const page = {
        ...schema,
        fields: [{ key: 'body', type: 'blocks', settings: {} }],
    } as unknown as ModelSchemaJson;
    const hero = { id: 'bbbb2222', type: 'hero', data: {} };
    const text = { id: 'aaaa1111', type: 'text', data: {} };
    const { errorsInside, updateValue, submit } = useEntryForm(page, {
        body: [text, hero],
    });

    submit('/entries', 'put');
    visit.mock.calls[0][1].onError({
        'fields.body.1.data.title': 'Title in block 2 (Hero) is required.',
    });
    updateValue('body', [{ ...text, id: 'cccc3333' }, text, hero]);

    expect(errorsInside.value).toEqual({
        body: {
            'bbbb2222.data.title': 'Title in block 2 (Hero) is required.',
        },
    });
});
