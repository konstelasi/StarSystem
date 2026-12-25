/**
 * The Website page's address table: which models the site publishes, and where.
 * These are the choices a row can make, kept apart from the page so the
 * rules are testable. The server checks every row again when it is saved.
 */

export type SiteField = {
    uuid: string;
    label: string;
    type: string;
    filterable: boolean;
    required: boolean;
    /** Whether the database has finished preparing the field for searching. */
    indexed: boolean;
};

export type SiteModel = {
    id: number;
    label: string;
    slug: string;
    /** Whether anyone may read its entries, which an address needs. */
    public: boolean;
    /** The tick box that publishes an entry, if the model has one. */
    published_field: string | null;
    fields: SiteField[];
};

export type SiteRoute = {
    model_id: number | null;
    path: string;
    slug_field: string | null;
    title_field: string | null;
    list: boolean;
    home_slug: string | null;
    label: string;
    /** Null lets the site choose by itself. */
    description_field: string | null;
    image_field: string | null;
    /** The tick box that puts a page at the root address in the menu. */
    menu_field: string | null;
};

/** Field types that can name an entry on a page. Mirrors FrontendSettings::TITLE_TYPES. */
export const TITLE_TYPES = ['text', 'textarea', 'email', 'url'];

/** Fields that can hold an entry's address: required, filterable text. */
export function addressFields(model: SiteModel | undefined): SiteField[] {
    return (model?.fields ?? []).filter(
        (field) => field.type === 'text' && field.filterable && field.required,
    );
}

export function titleFields(model: SiteModel | undefined): SiteField[] {
    return (model?.fields ?? []).filter((field) =>
        TITLE_TYPES.includes(field.type),
    );
}

/** Fields that can describe an entry. Mirrors FrontendSettings::DESCRIPTION_TYPES. */
export function descriptionFields(model: SiteModel | undefined): SiteField[] {
    return (model?.fields ?? []).filter((field) =>
        ['text', 'textarea', 'rich_text'].includes(field.type),
    );
}

export function imageFields(model: SiteModel | undefined): SiteField[] {
    return (model?.fields ?? []).filter((field) => field.type === 'file');
}

/** Tick boxes that can put a page in the menu, without the one that publishes it. */
export function menuFields(model: SiteModel | undefined): SiteField[] {
    return (model?.fields ?? []).filter(
        (field) =>
            field.type === 'checkbox' &&
            field.filterable &&
            field.uuid !== model?.published_field,
    );
}

/**
 * The row without the choices its address has no control for, so one made
 * before the address changed can't block saving.
 */
export function forSaving(route: SiteRoute): SiteRoute {
    return route.path === ''
        ? { ...route, list: false }
        : { ...route, home_slug: null, menu_field: null };
}

/** Whether a field is picked in a row but not yet usable. */
export function stillIndexing(field: SiteField): boolean {
    return !field.indexed;
}

/**
 * A model's slug as an address: lowercase words joined by single hyphens,
 * which is what an address can be.
 */
export function addressFromSlug(slug: string): string {
    return slug
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 64);
}

/**
 * A new row for a model. It starts at an address named after the model,
 * unless another row has that, with the first fields that can do each job.
 */
export function newRoute(
    model: SiteModel,
    takenPaths: readonly string[],
): SiteRoute {
    const path = addressFromSlug(model.slug);

    return {
        model_id: model.id,
        path: takenPaths.includes(path) ? '' : path,
        slug_field: addressFields(model)[0]?.uuid ?? null,
        title_field: titleFields(model)[0]?.uuid ?? null,
        list: false,
        home_slug: null,
        label: model.label,
        description_field: null,
        image_field: null,
        menu_field: null,
    };
}

/**
 * The row with another model chosen: the fields are the new model's, and
 * the menu label follows the model if it still carried the old one's name.
 */
export function withModel(
    route: SiteRoute,
    model: SiteModel,
    previous: SiteModel | undefined,
): SiteRoute {
    return {
        ...route,
        model_id: model.id,
        slug_field: addressFields(model)[0]?.uuid ?? null,
        title_field: titleFields(model)[0]?.uuid ?? null,
        description_field: null,
        image_field: null,
        menu_field: null,
        label:
            route.label === '' || route.label === previous?.label
                ? model.label
                : route.label,
    };
}

/**
 * Where an entry of the row appears, for the line under the address.
 */
export function entryAddress(route: SiteRoute): string {
    return route.path === '' ? '/address' : `/${route.path}/address`;
}
