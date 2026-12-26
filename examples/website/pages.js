// The layout and the pages. Each page function gives { status, body }.

import { blocks, picture } from './blocks.js';
import { html, richText } from './html.js';

// The API gives times in UTC and doesn't say which time zone the site is in.
const DATE = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'long',
    timeZone: 'UTC',
});

const toAddress = (address) =>
    address === 'home' ? '/' : `/${encodeURIComponent(address)}`;

const toNews = (address) => `/news/${encodeURIComponent(address)}`;

export function layout({ title, main, menu = [], bar }) {
    return String(
        html`<!doctype html>
            <html lang="en">
                <head>
                    <meta charset="utf-8" />
                    <meta
                        name="viewport"
                        content="width=device-width, initial-scale=1"
                    />
                    <title>${title}</title>
                    <link rel="stylesheet" href="/style.css" />
                </head>
                <body>
                    ${bar && html`<p class="bar" role="status">${bar}</p>`}
                    <nav>
                        <a href="/">Home</a>
                        ${menu.map(
                            ({ fields }) =>
                                html`<a href="${toAddress(fields.address)}"
                                    >${fields.title}</a
                                >`,
                        )}
                        <a href="/news">News</a>
                    </nav>
                    <main>${main}</main>
                </body>
            </html>`,
    );
}

// A page that only has something to say.
export function message(status, title, text) {
    const main = html`<h1>${title}</h1>
        <p>${text}</p>`;

    return { status, body: layout({ title, main }) };
}

export const notFound = () =>
    message(404, 'Page not found', 'There is nothing at this address.');

// The pages ticked "In the menu", oldest first, as StarSystem's own website
// has them. A page still shows when only this request fails.
export async function menu(app, get) {
    try {
        const found = await get('entries/pages', {
            'filter[in_menu]': 'true',
            sort: 'created_at',
            fields: 'title,address',
            limit: '100',
        });

        return found?.data ?? [];
    } catch (error) {
        app.log(`The menu could not be read. ${error.message}`);

        return [];
    }
}

async function byAddress(api, model, address) {
    // The API refuses to compare a field with a longer text.
    if (address.length > 4096) {
        return null;
    }

    const found = await api.read(`entries/${model}`, {
        'filter[address]': address,
        limit: '1',
    });
    const entry = found?.data[0];

    // A filter ignores upper and lower case, and our addresses don't.
    return entry?.fields.address === address ? entry : null;
}

// What an entry of each model looks like, for visitors and in a preview.
export function pageContent(entry, options) {
    const { title, body } = entry.fields;
    const headed = body?.[0]?.type === 'hero' && body[0].data?.title;

    return html`${!headed && html`<h1>${title}</h1>`}${blocks(body, options)}`;
}

export function newsContent(entry, { starsystem }) {
    const { title, picture: file, body } = entry.fields;

    return html`<article>
        <h1>${title}</h1>
        <p class="date">
            <time datetime="${entry.created_at}"
                >${DATE.format(new Date(entry.created_at))}</time
            >
        </p>
        ${picture(file)} ${richText(body, starsystem)}
    </article>`;
}

async function entryPage(app, model, address, content) {
    const [entry, items] = await Promise.all([
        byAddress(app.api, model, address),
        menu(app, app.api.read),
    ]);

    if (!entry) {
        return notFound();
    }

    const main = content(entry, { starsystem: app.starsystem });

    return {
        status: 200,
        body: layout({ title: entry.fields.title, menu: items, main }),
    };
}

export const page = (app, address) =>
    entryPage(app, 'pages', address, pageContent);

export const newsEntry = (app, address) =>
    entryPage(app, 'news', address, newsContent);

export async function newsList(app, cursor) {
    const query = {
        limit: '10',
        fields: 'title,address,summary,picture',
        ...(cursor !== null && { cursor }),
    };
    const [found, items] = await Promise.all([
        app.api.read('entries/news', query).catch((error) => {
            // Somebody changed the cursor in the address.
            if (cursor !== null && error.status === 400) {
                return null;
            }

            throw error;
        }),
        menu(app, app.api.read),
    ]);

    if (!found) {
        return notFound();
    }

    const { data, next_cursor: next } = found;
    const empty = data.length === 0 && cursor === null && next === null;

    const main = html`<h1>News</h1>
        ${empty && html`<p>There is no news yet.</p>`}
        ${data.map(
            ({ fields }) =>
                html`<article>
                    <h2>
                        <a href="${toNews(fields.address)}">${fields.title}</a>
                    </h2>
                    ${picture(fields.picture)}
                    <p>${fields.summary}</p>
                </article>`,
        )}
        ${next && html`<p><a href="/news?cursor=${next}">Older news</a></p>`}`;

    return {
        status: 200,
        body: layout({ title: 'News', menu: items, main }),
    };
}
