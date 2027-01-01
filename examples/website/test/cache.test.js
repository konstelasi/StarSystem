import assert from 'node:assert/strict';
import test from 'node:test';

import { entry, website } from './stand-in.js';

const home = entry(1, { address: 'home', title: 'Welcome', body: [] });

void test('an answer is kept for a minute', async (t) => {
    const site = await website(t, { pages: [home] });

    await site.get('/');
    await site.get('/');
    // The page and the menu.
    assert.equal(site.requests.length, 2);

    site.clock.time += 59_000;
    await site.get('/');
    assert.equal(site.requests.length, 2);

    site.clock.time += 2_000;
    await site.get('/');
    assert.equal(site.requests.length, 4);
});

void test('two visits at once ask once', async (t) => {
    const site = await website(t, { pages: [home] });

    await Promise.all([site.get('/'), site.get('/'), site.get('/')]);

    assert.equal(site.requests.length, 2);
});

void test('a failure is not kept, and is answered with 503', async (t) => {
    const site = await website(t, { pages: [home], down: true });
    const { status, headers, body } = await site.get('/?secret=1');

    assert.equal(status, 503);
    assert.equal(headers.get('retry-after'), '60');
    assert.equal(headers.get('cache-control'), 'no-store');
    assert.match(body, /Not available right now/);
    assert.doesNotMatch(body, /localhost|server_error/);
    assert.ok(site.logged.some((line) => line.includes('GET / failed.')));
    assert.ok(!site.logged.join().includes('secret'));

    site.table.down = false;
    assert.equal((await site.get('/')).status, 200);
});

void test('a page still shows when only the menu fails', async (t) => {
    const site = await website(t, { pages: [home], menuDown: true });
    const { status, body } = await site.get('/');

    assert.equal(status, 200);
    assert.match(body, /<a href="\/news">News<\/a>/);
    assert.match(site.logged.join(), /The menu could not be read/);
});

void test('StarSystem that does not answer at all is a 503', async (t) => {
    const site = await website(t, {}, { starsystem: 'http://localhost:1' });

    assert.equal((await site.get('/')).status, 503);
});
