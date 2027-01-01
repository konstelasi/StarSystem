import assert from 'node:assert/strict';
import test from 'node:test';

import { entry, website } from './stand-in.js';

const draft = () =>
    entry(
        3,
        {
            address: 'about',
            title: 'About us',
            body: [{ id: 'a', type: 'shop.product', data: null }],
        },
        false,
    );

const trade = (site, code = 'spc_one') =>
    site.get(`/preview?preview_code=${code}`);

const visit = (site, answer) =>
    site.get(answer.headers.get('location'), {
        headers: { Cookie: answer.headers.get('set-cookie').split(';')[0] },
    });

const withDraft = (t, settings) =>
    website(
        t,
        {
            pages: [draft()],
            codes: { spc_one: { model: 'pages', id: 3 } },
        },
        settings,
    );

void test('a code becomes a cookie and an address without it', async (t) => {
    const site = await withDraft(t);
    const answer = await trade(site);

    assert.equal(answer.status, 303);
    assert.equal(answer.headers.get('location'), '/preview/pages/3');
    assert.equal(
        answer.headers.get('set-cookie'),
        'preview=spt_1.signature; Path=/preview/pages/3; Max-Age=3600; HttpOnly; SameSite=Lax',
    );
    assert.equal(answer.headers.get('cache-control'), 'private, no-store');
    assert.equal(answer.headers.get('x-robots-tag'), 'noindex');
});

void test('with https the cookie is Secure', async (t) => {
    const site = await withDraft(t, { site: 'https://www.example.com' });

    assert.match((await trade(site)).headers.get('set-cookie'), /; Secure$/);
});

void test('the draft shows with its bar and stays out of the cache', async (t) => {
    const site = await withDraft(t);
    const answer = await trade(site);
    const page = await visit(site, answer);

    assert.equal(page.status, 200);
    assert.match(page.body, /role="status">This is a preview\. Visitors/);
    assert.match(page.body, /<h1>About us<\/h1>/);
    assert.match(page.body, /a block of the type "shop\.product" yet/);
    assert.equal(page.headers.get('cache-control'), 'private, no-store');

    const before = site.requests.length;
    await visit(site, answer);
    assert.equal(site.requests.length, before + 2);

    // Neither the draft nor the menu read for it was kept.
    assert.equal((await site.get('/about')).status, 404);
    assert.equal(site.requests.length, before + 4);
});

void test('a published entry and a news entry are previewed too', async (t) => {
    const story = entry(4, { title: 'Story', body: '<p>Text.</p>' });
    const site = await website(t, {
        news: [story],
        codes: { spc_one: { model: 'news', id: 4 } },
    });
    const page = await visit(site, await trade(site));

    assert.match(page.body, /This is a preview of a page that is online\./);
    assert.match(page.body, /<p>Text\.<\/p>/);
});

void test('a used code and a missing cookie say the preview has ended', async (t) => {
    const site = await withDraft(t);
    await trade(site);

    for (const path of ['/preview?preview_code=spc_one', '/preview/pages/3']) {
        const { status, body, headers } = await site.get(path);

        assert.equal(status, 401, path);
        assert.match(body, /This preview has ended/);
        assert.match(body, /press the preview button again/);
        assert.equal(headers.get('cache-control'), 'private, no-store');
    }

    const forged = await site.get('/preview/pages/3', {
        headers: { Cookie: 'preview=spt_9.forged' },
    });
    assert.equal(forged.status, 401);
});

void test('a model this website has no page for is not found', async (t) => {
    const site = await website(t, {
        codes: { spc_one: { model: 'recipes', id: 1 } },
    });
    const { status, body } = await trade(site);

    assert.equal(status, 404);
    assert.match(body, /This website has no page for recipes\./);
});

void test('no code, another address and HEAD use nothing up', async (t) => {
    const site = await withDraft(t);

    assert.equal((await site.get('/preview')).status, 404);
    assert.equal((await site.get('/preview/recipes/3')).status, 404);
    assert.equal((await site.get('/preview/pages/x')).status, 404);
    assert.equal(
        (await site.get('/preview?preview_code=spc_one', { method: 'HEAD' }))
            .status,
        405,
    );
    assert.equal(site.requests.length, 0);
});

void test('a failed preview logs no code', async (t) => {
    const site = await withDraft(t);
    site.table.down = true;

    assert.equal((await trade(site)).status, 503);
    assert.ok(!site.logged.join().includes('spc_'));
});
