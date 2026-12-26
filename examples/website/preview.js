// Shows one draft to the person who pressed Preview in StarSystem. The code in
// the address is traded on this server for a token, which only a cookie holds.

import * as pages from './pages.js';

// The models this website has a page for.
const CONTENT = new Map([
    ['pages', pages.pageContent],
    ['news', pages.newsContent],
]);

const ended = () =>
    pages.message(
        401,
        'This preview has ended',
        'Go back to StarSystem and press the preview button again.',
    );

// GET /preview?preview_code=…
export async function trade(app, code) {
    if (!code) {
        return pages.notFound();
    }

    const pass = await app.api.tradeCode(code);

    if (!pass) {
        return ended();
    }

    // Where to go comes from StarSystem's answer, not from the address.
    if (!CONTENT.has(pass.model) || !Number.isInteger(pass.id)) {
        return pages.message(
            404,
            'No page for this',
            `This website has no page for ${pass.model}.`,
        );
    }

    // The path keeps the cookies of two previews in two tabs apart.
    const path = `/preview/${pass.model}/${pass.id}`;
    const left = (Date.parse(pass.expires_at) - app.now()) / 1000;
    const cookie = [
        `preview=${pass.token}`,
        `Path=${path}`,
        `Max-Age=${Math.max(0, Math.floor(left))}`,
        'HttpOnly',
        'SameSite=Lax',
        ...(app.site.startsWith('https:') ? ['Secure'] : []),
    ].join('; ');

    return { status: 303, headers: { Location: path, 'Set-Cookie': cookie } };
}

// GET /preview/{model}/{id}
export async function show(app, model, id, cookies = '') {
    const content = CONTENT.get(model);

    if (!content || !/^[1-9]\d*$/.test(id)) {
        return pages.notFound();
    }

    const token = /(?:^|;)\s*preview=([\w.-]+)/.exec(cookies)?.[1];
    const entry = token && (await app.api.readPreview(model, id, token));

    if (!entry) {
        return ended();
    }

    const body = pages.layout({
        title: entry.fields.title,
        menu: await pages.menu(app, app.api.ask),
        bar: entry.published
            ? 'This is a preview of a page that is online.'
            : "This is a preview. Visitors can't see this yet.",
        main: content(entry, { starsystem: app.starsystem, preview: true }),
    });

    return { status: 200, body };
}
