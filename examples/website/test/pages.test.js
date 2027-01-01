import assert from 'node:assert/strict';
import test from 'node:test';

import { entry, file, website } from './stand-in.js';

const home = entry(1, { address: 'home', title: 'Welcome', body: [] });
const about = entry(2, {
    address: 'about',
    title: 'About us',
    body: [],
    in_menu: true,
});
const news = (id) =>
    entry(id, {
        address: `story-${id}`,
        title: `Story ${id}`,
        summary: `What happened ${id}`,
        picture: null,
        body: '<p>The whole story.</p>',
    });

void test('the home page is shown with its menu', async (t) => {
    const site = await website(t, { pages: [home, about] });
    const { status, body, headers } = await site.get('/');

    assert.equal(status, 200);
    assert.match(body, /<title>Welcome<\/title>/);
    assert.match(body, /<a href="\/about"\s*>About us<\/a\s*>/);
    assert.match(body, /<a href="\/news">News<\/a>/);
    assert.equal(headers.get('cache-control'), 'public, max-age=60');
    assert.equal((await site.get('/home')).headers.get('location'), '/');
});

void test('news comes ten to a page, newest first', async (t) => {
    const all = Array.from({ length: 12 }, (_, i) => news(i + 1));
    const site = await website(t, { news: all });

    const first = await site.get('/news');
    assert.match(first.body, /Story 12[\s\S]*Story 3</);
    assert.doesNotMatch(first.body, /Story 2</);
    assert.match(first.body, /<a href="\/news\?cursor=10">Older news<\/a>/);

    const second = await site.get('/news?cursor=10');
    assert.match(second.body, /Story 2</);
    assert.doesNotMatch(second.body, /Older news/);
    assert.equal((await site.get('/news?cursor=bad')).status, 404);
});

void test('an empty news list says so', async (t) => {
    const site = await website(t);

    assert.match((await site.get('/news')).body, /There is no news yet\./);
});

void test('one news entry has its date, picture and text', async (t) => {
    const story = news(5);
    story.fields.picture = file('oven.png');
    const site = await website(t, { news: [story] });
    const { status, body } = await site.get('/news/story-5');

    assert.equal(status, 200);
    assert.match(body, /<h1>Story 5<\/h1>/);
    assert.match(
        body,
        /<time datetime="2026-12-05T10:00:00Z"\s*>5 December 2026<\/time/,
    );
    assert.match(body, /alt="Bread in an oven"/);
    assert.match(body, /<p>The whole story\.<\/p>/);
});

void test('an address with nothing published is not found', async (t) => {
    const draft = entry(3, { address: 'plans', title: 'Secret' }, false);
    const site = await website(t, { pages: [home, about, draft] });

    for (const path of [
        '/nothing',
        '/About',
        '/plans',
        '/%E0%A4',
        '/news/nothing',
        '/news/',
        '/a/b',
    ]) {
        const { status, body, headers } = await site.get(path);

        assert.equal(status, 404, path);
        assert.match(body, /Page not found/);
        assert.equal(headers.get('cache-control'), 'no-store');
    }
});

void test('a method an address does not take is refused', async (t) => {
    const site = await website(t, { pages: [about] });
    const posted = await site.get('/about', { method: 'POST' });

    assert.equal(posted.status, 405);
    assert.equal(posted.headers.get('allow'), 'GET, HEAD');
    assert.equal((await site.get('/about', { method: 'HEAD' })).status, 200);
    assert.equal((await site.get('/style.css')).status, 200);
});
