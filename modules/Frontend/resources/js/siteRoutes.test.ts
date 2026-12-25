import { expect, test } from 'vite-plus/test';
import {
    addressFields,
    addressFromSlug,
    descriptionFields,
    entryAddress,
    forSaving,
    imageFields,
    leftOutOfOrder,
    menuFields,
    newRoute,
    orderChoices,
    orderValue,
    titleFields,
    withModel,
    withOrder,
} from './siteRoutes';
import type { SiteField, SiteModel } from './siteRoutes';

const field = (
    uuid: string,
    type: string,
    changes: Partial<SiteField> = {},
): SiteField => ({
    uuid,
    label: uuid,
    type,
    filterable: false,
    required: false,
    indexed: true,
    ...changes,
});

const posts: SiteModel = {
    id: 3,
    label: 'Posts',
    slug: 'blog_posts',
    public: true,
    published_field: null,
    fields: [
        field('title', 'text'),
        field('slug', 'text', { filterable: true, required: true }),
        field('loose', 'text', { filterable: true }),
        field('plain', 'text', { required: true }),
        field('summary', 'textarea'),
        field('body', 'rich_text'),
        field('live', 'checkbox', { filterable: true }),
        field('draft', 'checkbox'),
    ],
};

test('only a required, filterable text field can hold an address', () => {
    expect(addressFields(posts).map((f) => f.uuid)).toEqual(['slug']);
    expect(addressFields(undefined)).toEqual([]);
});

test('a title can be text, a text area, an email or a link', () => {
    expect(titleFields(posts).map((f) => f.uuid)).toEqual([
        'title',
        'slug',
        'loose',
        'plain',
        'summary',
    ]);
});

test('a model slug becomes an address of lowercase words and single hyphens', () => {
    expect(addressFromSlug('blog_posts')).toBe('blog-posts');
    expect(addressFromSlug('News & Events')).toBe('news-events');
    expect(addressFromSlug('__x__')).toBe('x');
    expect(addressFromSlug('a'.repeat(80))).toHaveLength(64);
});

test('a new row starts at an address named after the model, with the first fields that fit', () => {
    expect(newRoute(posts, [])).toEqual({
        model_id: 3,
        path: 'blog-posts',
        slug_field: 'slug',
        title_field: 'title',
        list: false,
        home_slug: null,
        label: 'Posts',
        description_field: null,
        image_field: null,
        menu_field: null,
        order_field: null,
        order_down: false,
        hide_past: false,
    });
});

const agenda: SiteModel = {
    ...posts,
    fields: [
        field('day', 'datetime', { filterable: true }),
        field('price', 'number', { filterable: true, indexed: false }),
        field('seats', 'range', { filterable: true }),
        field('name', 'text', { filterable: true }),
        field('notes', 'textarea', { filterable: true }),
        field('doors', 'datetime'),
    ],
};

test('a list can be put in order by a filterable date, number or text field', () => {
    expect(orderChoices(agenda).map((choice) => choice.label)).toEqual([
        'day, earliest first',
        'day, latest first',
        'price, lowest first (still being indexed)',
        'price, highest first (still being indexed)',
        'seats, lowest first',
        'seats, highest first',
        'name, A to Z',
    ]);
    expect(leftOutOfOrder(agenda)).toBe(true);
    expect(leftOutOfOrder(undefined)).toBe(false);
    expect(orderChoices(undefined)).toEqual([]);
});

test('only a list in date order can leave out what is over', () => {
    const row = newRoute(agenda, []);
    const byDay = withOrder(row, 'day:down', agenda);

    expect(byDay).toMatchObject({ order_field: 'day', order_down: true });
    expect(orderValue(byDay)).toBe('day:down');

    const hiding = { ...byDay, hide_past: true };

    expect(withOrder(hiding, 'day:up', agenda).hide_past).toBe(true);
    expect(withOrder(hiding, 'name:up', agenda).hide_past).toBe(false);

    const newest = withOrder(hiding, 'newest', agenda);

    expect(newest).toMatchObject({ order_field: null, hide_past: false });
    expect(orderValue(newest)).toBe('newest');
});

test('a description is text, and a picture is a file', () => {
    const shop: SiteModel = {
        ...posts,
        fields: [...posts.fields, field('photo', 'file')],
    };

    expect(descriptionFields(shop).map((f) => f.uuid)).toEqual([
        'title',
        'slug',
        'loose',
        'plain',
        'summary',
        'body',
    ]);
    expect(imageFields(shop).map((f) => f.uuid)).toEqual(['photo']);
    expect(imageFields(undefined)).toEqual([]);
});

test('a new row takes no address that another row has', () => {
    expect(newRoute(posts, ['blog-posts']).path).toBe('');
});

test('a model with no field that can hold an address leaves it for the person to fix', () => {
    const bare: SiteModel = {
        id: 4,
        label: 'Bare',
        slug: 'bare',
        public: true,
        published_field: null,
        fields: [],
    };

    expect(newRoute(bare, []).slug_field).toBeNull();
    expect(newRoute(bare, []).title_field).toBeNull();
});

test('choosing another model swaps the fields and follows the label only while it was the old name', () => {
    const pages: SiteModel = {
        id: 5,
        label: 'Pages',
        slug: 'pages',
        public: true,
        published_field: null,
        fields: [
            field('s', 'text', { filterable: true, required: true }),
            field('t', 'text'),
        ],
    };
    const row = {
        ...newRoute(posts, []),
        list: true,
        description_field: 'summary',
    };

    expect(withModel(row, pages, posts)).toMatchObject({
        model_id: 5,
        slug_field: 's',
        title_field: 's',
        description_field: null,
        label: 'Pages',
        list: true,
        path: 'blog-posts',
    });
    expect(withModel({ ...row, label: 'Journal' }, pages, posts).label).toBe(
        'Journal',
    );
});

test('the line under the address shows where an entry will appear', () => {
    const row = newRoute(posts, []);

    expect(entryAddress(row)).toBe('/blog-posts/address');
    expect(entryAddress({ ...row, path: '' })).toBe('/address');
});

test('the menu box is a filterable tick box other than the published one', () => {
    expect(menuFields(posts).map((f) => f.uuid)).toEqual(['live']);
    expect(menuFields({ ...posts, published_field: 'live' })).toEqual([]);
    expect(menuFields(undefined)).toEqual([]);
});

test('a row is saved without what its address has no control for', () => {
    const row = {
        ...newRoute(posts, []),
        list: true,
        home_slug: 'home',
        menu_field: 'live',
    };

    expect(forSaving(row)).toMatchObject({
        list: true,
        home_slug: null,
        menu_field: null,
    });
    expect(forSaving({ ...row, path: '' })).toMatchObject({
        list: false,
        home_slug: 'home',
        menu_field: 'live',
    });

    const ordered = { ...row, order_field: 'day', hide_past: true };

    expect(forSaving(ordered)).toMatchObject({ order_field: 'day' });
    expect(forSaving({ ...ordered, list: false })).toMatchObject({
        order_field: null,
        hide_past: false,
    });
});
