// @vitest-environment page
import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test';
import { nextTick } from 'vue';
import { useEntryForm } from '@/composables/useEntryForm';
import { copyValues } from '@/lib/entryCopy';
import { forgetAll, keep, kept } from '@/lib/keptText';
import type { ModelSchemaJson } from '@/types/schema';

const visit = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));
const guard = vi.hoisted(() => ({ leave: () => {} }));

vi.mock('@/composables/useLeaveGuard', () => ({
    LEAVE_MESSAGE: '',
    useLeaveGuard: (_: unknown, __: string, onLeave?: () => void) => {
        guard.leave = onLeave ?? (() => {});
    },
}));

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

    options.onSuccess({ component: 'admin/entries/Edit' });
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

const KEY = 'starsystem.kept.1.1.new';
const keeping = { keep: { key: KEY } };

/** A new entry of `shop`, or one opened at a version. */
function open(stored?: Record<string, unknown>, version?: number) {
    visit.mockClear();

    return useEntryForm(shop, stored, version, null, keeping);
}

/** Lets the watchers run and the wait pass. */
async function wait(milliseconds = 1000) {
    await nextTick();
    vi.advanceTimersByTime(milliseconds);
}

/** Text an earlier visit left. */
function left(fields: Record<string, unknown>, version: number | null = null) {
    keep(KEY, [
        {
            id: 'earlier',
            at: Date.now(),
            version,
            fields: Object.fromEntries(
                Object.entries(fields).map(([key, value]) => [
                    key,
                    { type: 'text', value },
                ]),
            ),
            extra: {},
        },
    ]);
}

beforeEach(() => {
    vi.useFakeTimers();
    localStorage.clear();
});

afterEach(() => {
    vi.useRealTimers();
});

test('nothing is kept on opening, and only the changed fields after a second', async () => {
    const { updateValue, keptText } = open({ title: 'Roti', slug: 'roti' }, 4);

    await wait();
    expect(kept(KEY)).toEqual([]);
    expect(keptText.value).toBeNull();

    updateValue('title', 'Bread');
    await wait(999);
    expect(kept(KEY)).toEqual([]);

    await wait(1);
    expect(kept(KEY)[0]?.version).toBe(4);
    expect(kept(KEY)[0]?.fields).toEqual({
        title: { type: 'text', value: 'Bread' },
    });

    updateValue('title', 'Roti');
    await wait();
    expect(kept(KEY)).toEqual([]);
});

test('earlier text waits for an answer and is put back as typed', async () => {
    left({ title: 'Roti', slug: 'roti' });

    const { values, keptText, putBack, updateValue } = open();

    await wait();
    expect(keptText.value?.savedSince).toBe(false);
    expect(values.value.title).toBe('');

    putBack();
    expect(values.value).toEqual({ title: 'Roti', slug: 'roti' });
    expect(keptText.value).toBeNull();
    expect(visit).not.toHaveBeenCalled();

    // The address still follows its title, as it did before.
    updateValue('title', 'Roti sobek');
    expect(values.value.slug).toBe('roti-sobek');
});

test('it says when the entry was saved after the text was kept', () => {
    left({ title: 'Mine' }, 1);

    const { keptText } = open({ title: 'Theirs', slug: 'roti' }, 2);

    expect(keptText.value?.savedSince).toBe(true);
});

test('words put back from an older version go on saying so', async () => {
    left({ title: 'Mine' }, 1);

    const stored = { title: 'Theirs', slug: 'roti' };
    const first = open(stored, 2);

    first.putBack();
    await wait();

    // The tab is dropped before anything is saved.
    const later = open(stored, 2);

    expect(later.keptText.value?.savedSince).toBe(true);

    // Once the form has the entry as it is now, what is typed is new.
    later.putBack();
    later.takeTheirs({ title: 'Newer', slug: 'roti' }, 3);
    later.updateValue('title', 'Typed now');
    await wait();

    expect(open(stored, 3).keptText.value?.savedSince).toBe(false);
});

test('text the entry holds by now is not offered', () => {
    left({ title: 'Roti' }, 1);

    expect(open({ title: 'Roti' }, 2).keptText.value).toBeNull();
    expect(kept(KEY)).toEqual([]);
});

test('a field that changed type or is locked is left out', () => {
    keep(KEY, [
        {
            id: 'earlier',
            at: Date.now(),
            version: null,
            fields: {
                title: { type: 'number', value: 5 },
                gone: { type: 'text', value: 'x' },
                slug: { type: 'text', value: 'roti' },
            },
            extra: {},
        },
    ]);

    const { values, putBack } = useEntryForm(
        shop,
        undefined,
        undefined,
        null,
        keeping,
    );

    putBack();
    expect(values.value).toEqual({ title: '', slug: 'roti' });

    left({ slug: 'roti' });
    expect(
        useEntryForm(shop, undefined, undefined, 'slug', keeping).keptText
            .value,
    ).toBeNull();
});

test('earlier text stays until answered, and can be thrown away', async () => {
    left({ slug: 'old' });

    const { updateValue, keptText, discardKept } = open(
        { title: 'Roti', slug: 'roti' },
        1,
    );

    updateValue('title', 'Bread');
    await wait();
    updateValue('title', 'Roti');
    await wait();
    expect(kept(KEY)[0]?.fields.slug.value).toBe('old');

    discardKept();
    expect(keptText.value).toBeNull();
    expect(kept(KEY)).toEqual([]);
});

test('throwing it away still keeps what is typed now', async () => {
    left({ slug: 'old' });

    const { updateValue, discardKept } = open(
        { title: 'Roti', slug: 'roti' },
        1,
    );

    updateValue('title', 'Bread');
    discardKept();
    await wait();

    expect(Object.keys(kept(KEY)[0]?.fields ?? {})).toEqual(['title']);
});

test('a save clears it, and only when an entries page comes back', async () => {
    const { updateValue, submit } = open({ title: 'Roti', slug: 'roti' }, 1);

    updateValue('title', 'Bread');
    await nextTick();
    submit('/entries/1', 'put');
    // Kept before the request leaves, without waiting.
    expect(kept(KEY)[0]?.fields.title.value).toBe('Bread');

    visit.mock.calls[0][1].onSuccess({ component: 'admin/entries/Edit' });
    await wait();
    expect(kept(KEY)).toEqual([]);
});

test('a save that lands on the login page keeps the text', async () => {
    const { updateValue, submit, takeTheirs } = open(
        { title: 'Roti', slug: 'roti' },
        1,
    );

    updateValue('title', 'Bread');
    await nextTick();
    submit('/entries/1', 'put', () => takeTheirs({ title: 'Roti' }, 1));
    visit.mock.calls[0][1].onSuccess({ component: 'auth/Login' });
    await wait();

    expect(kept(KEY)[0]?.fields.title.value).toBe('Bread');
});

test('leaving on purpose drops what was typed, not what waits', async () => {
    left({ slug: 'old' });
    open({ title: 'Roti', slug: 'roti' }, 1);
    guard.leave();
    expect(kept(KEY)).not.toEqual([]);

    const { updateValue } = open({ title: 'Roti', slug: 'roti' }, 1);

    updateValue('title', 'Bread');
    await wait();
    guard.leave();
    await wait();
    expect(kept(KEY)[0]?.fields).toEqual({
        slug: { type: 'text', value: 'old' },
    });
});

test('a save leaves earlier text nobody answered about', async () => {
    left({ slug: 'old' }, 1);

    const { updateValue, submit, takeTheirs, keptText } = open(
        { title: 'Roti', slug: 'roti' },
        1,
    );

    updateValue('title', 'Bread');
    await wait();
    submit('/entries/1', 'put', () =>
        takeTheirs({ title: 'Bread', slug: 'roti' }, 2),
    );
    visit.mock.calls[0][1].onSuccess({ component: 'admin/entries/Edit' });
    await wait();

    expect(keptText.value?.savedSince).toBe(true);
    expect(kept(KEY)[0]?.fields).toEqual({
        slug: { type: 'text', value: 'old' },
    });
});

test('typing before answering keeps the earlier text beside the new', async () => {
    const stored = { title: 'Roti', slug: 'roti' };
    left({ slug: 'old' }, 1);
    open(stored, 1).updateValue('slug', 'new');
    await wait();

    // The tab is dropped here, and the next visit asks about both.
    const later = open(stored, 1);

    expect(later.keptText.value?.more).toBe(true);
    later.putBack();
    expect(later.values.value.slug).toBe('new');
    expect(later.keptText.value?.more).toBe(false);
    later.putBack();
    expect(later.values.value.slug).toBe('old');

    // The newer words were in the form, so they are offered once more.
    expect(later.keptText.value?.replacesTyped).toBe(true);
    later.putBack();
    expect(later.values.value.slug).toBe('new');
});

test('kept texts for different fields all go back, and nothing waits', () => {
    left({ slug: 'old' }, 1);

    const stored = { title: 'Roti', slug: 'roti' };
    const first = open(stored, 1);

    first.updateValue('title', 'Bread');
    first.submit('/entries/1', 'put');

    const later = open(stored, 1);

    later.putBack();
    later.putBack();
    expect(later.values.value).toEqual({ title: 'Bread', slug: 'old' });
    expect(later.keptText.value).toBeNull();
});

test('what was typed before answering outlasts the text put over it', async () => {
    left({ slug: 'monday' }, 1);

    const stored = { title: 'Roti', slug: 'roti' };
    const first = open(stored, 1);

    expect(first.keptText.value?.replacesTyped).toBe(false);
    first.updateValue('slug', 'today');
    expect(first.keptText.value?.replacesTyped).toBe(true);
    first.putBack();
    expect(first.values.value.slug).toBe('monday');
    // Nothing is waiting to be written, so a tab closed now still has it.
    expect(held()).toContain('today');

    await wait();

    const later = open(stored, 1);

    later.putBack();
    later.putBack();
    expect([later.values.value.slug, held()]).toEqual([
        'today',
        expect.stringContaining('monday'),
    ]);
});

test('words set aside are offered as replaced until one of the two is kept', async () => {
    const stored = { title: 'Roti', slug: 'roti' };
    left({ slug: 'monday' }, 1);

    const first = open(stored, 1);

    first.updateValue('slug', 'today');
    expect(first.keptText.value?.replaced).toBe(false);

    first.putBack();
    expect(first.keptText.value?.replaced).toBe(true);
    first.putBack();
    expect(first.values.value.slug).toBe('today');
    expect(first.keptText.value?.replaced).toBe(true);

    // A later visit still knows where the other one came from.
    await wait();
    const later = open(stored, 1);

    later.putBack();
    expect(later.keptText.value?.replaced).toBe(true);
    later.discardKept();
    await wait();

    expect(later.values.value.slug).toBe('today');
    expect(later.keptText.value).toBeNull();
    expect(held()).not.toContain('monday');
});

test('text set aside keeps what went with it at the time', () => {
    const went = { from: 'earlier' };
    const keep = { key: KEY, extra: () => went };

    left({ slug: 'old' });

    const form = useEntryForm(shop, undefined, undefined, null, { keep });

    form.updateValue('slug', 'mine');
    went.from = 'mine';
    form.putBack();
    went.from = 'earlier';

    expect(form.putBack().extra).toEqual({ from: 'mine' });
});

test('each of two kept texts is thrown away on its own', async () => {
    const stored = { title: 'Roti', slug: 'roti' };
    left({ slug: 'old' }, 1);
    open(stored, 1).updateValue('title', 'Bread');
    await wait();

    const later = open(stored, 1);

    later.discardKept();
    expect(later.keptText.value).not.toBeNull();
    expect(kept(KEY)[0]?.fields).toEqual({
        slug: { type: 'text', value: 'old' },
    });

    later.discardKept();
    expect(later.keptText.value).toBeNull();
    expect(kept(KEY)).toEqual([]);
});

test('a tab put away keeps the last keystrokes at once', async () => {
    const { updateValue } = open();

    updateValue('title', 'Roti');
    await nextTick();
    window.dispatchEvent(new Event('pagehide'));

    expect(kept(KEY)[0]?.fields.title.value).toBe('Roti');
});

test('nothing more is kept once somebody signed out in another tab', async () => {
    const { updateValue } = open();

    updateValue('title', 'Roti');
    await wait(500);
    forgetAll();
    await wait();
    updateValue('title', 'Roti sobek');
    await wait();

    expect(kept(KEY)).toEqual([]);
});

test('blocks come back with the form', async () => {
    const page = {
        ...schema,
        fields: [{ key: 'body', type: 'blocks', settings: {} }],
    } as unknown as ModelSchemaJson;
    const list = [{ id: 'aaaa1111', type: 'text', data: { body: 'Hi' } }];
    const first = useEntryForm(page, { body: [] }, 1, null, keeping);

    first.updateValue('body', list);
    await wait();

    const second = useEntryForm(page, { body: [] }, 1, null, keeping);

    second.putBack();
    expect(second.values.value.body).toEqual(list);
});

test('a block hidden by a later save stays hidden when text is put back', async () => {
    const fields = [
        {
            uuid: 'c',
            key: 'body',
            label: 'Content',
            type: 'blocks',
            settings: {},
        },
    ];
    const page = { ...schema, fields } as unknown as ModelSchemaJson;
    const block = { id: 'aaaa1111', type: 'text', data: { body: 'Hi' } };
    const typed = { ...block, data: { body: 'Ho' } };
    const hidden = { ...block, hidden: true };
    const at = (value: unknown, version: number) =>
        useEntryForm(page, { body: [value] }, version, null, keeping);

    at(block, 1).updateValue('body', [typed]);
    await wait();

    const later = at(hidden, 2);

    expect(later.keptText.value?.labels).toEqual(['Content']);
    later.putBack();
    expect(later.values.value.body).toEqual([{ ...typed, hidden: true }]);

    // Nobody saved in between, so the person showed it again themselves.
    localStorage.clear();
    at(hidden, 1).updateValue('body', [typed]);
    await wait();

    const same = at(hidden, 1);

    same.putBack();
    expect(same.values.value.body).toEqual([typed]);
});

test('a copy keeps only what was changed, with where its blocks came from', async () => {
    const fields = [
        { uuid: 'a', key: 'title', type: 'text', settings: {} },
        { uuid: 'c', key: 'body', type: 'blocks', settings: {} },
    ];
    const page = { ...schema, fields } as unknown as ModelSchemaJson;
    const original = {
        title: 'Roti',
        body: [{ id: 'aaaa1111', type: 'text', data: { body: 'Hi' } }],
    };
    const openCopy = () => {
        const copied = copyValues(page.fields, original);
        const form = useEntryForm(page, undefined, undefined, null, {
            filled: copied.values,
            keep: { key: KEY, extra: () => ({ blockIds: copied.blockIds }) },
        });

        return { copied, ...form };
    };
    const first = openCopy();

    await wait();
    expect(first.dirty.value).toBe(true);
    expect(kept(KEY)).toEqual([]);

    const blocks = first.values.value.body as { id: string }[];
    first.updateValue('body', [{ ...blocks[0], data: { body: 'Ho' } }]);
    await wait();

    const second = openCopy();
    const { keys, extra } = second.putBack();

    expect(keys).toEqual(['body']);
    expect(extra.blockIds).toEqual(first.copied.blockIds);
    expect((second.values.value.body as { id: string }[])[0].id).toBe(
        blocks[0].id,
    );
    expect(second.values.value.title).toBe('Roti');
});

/** Everything the store holds for the place, as it stands. */
const held = () => localStorage.getItem(KEY) ?? '';

test('two tabs on one place keep their own text apart', async () => {
    const stored = { title: 'Roti', slug: 'roti' };
    const one = open(stored, 1);
    const two = open(stored, 1);

    one.updateValue('title', 'From one tab');
    await wait();
    two.updateValue('slug', 'from-two');
    await wait();
    expect(held()).toContain('From one tab');
    expect(held()).toContain('from-two');

    one.submit('/entries/1', 'put');
    visit.mock.calls[0][1].onSuccess({ component: 'admin/entries/Edit' });

    expect(held()).not.toContain('From one tab');
    expect(held()).toContain('from-two');
});

test('a form left open across a sign out leaves newer text alone', async () => {
    const before = open();
    const leaveBefore = guard.leave;

    before.updateValue('title', 'Before');
    await wait();
    forgetAll();
    await wait(1);

    open().updateValue('title', 'After signing in again');
    await wait();
    leaveBefore();

    expect(held()).toContain('After signing in again');
});
