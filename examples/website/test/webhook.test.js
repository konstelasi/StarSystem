import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import test from 'node:test';

import { entry, website } from './stand-in.js';

const SECRET = 'whsec_test';
const BODY = '{"event":"content.changed","changes":[],"more":false}';
const home = entry(1, { address: 'home', title: 'Welcome', body: [] });

const sign = (time, body = BODY, secret = SECRET) =>
    createHmac('sha256', secret).update(`${time}.${body}`).digest('hex');

const listening = (t) =>
    website(t, { pages: [home] }, { webhookSecret: SECRET });

const call = (site, header, body = BODY) =>
    site.get('/webhook', {
        method: 'POST',
        headers: { 'X-StarSystem-Signature': header },
        body,
    });

const now = (site) => Math.floor(site.clock.time / 1000);

void test('a genuine call empties the cache', async (t) => {
    const site = await listening(t);
    await site.get('/');
    const time = now(site);

    const { status, body } = await call(site, `t=${time},v1=${sign(time)}`);
    assert.equal(status, 204);
    assert.equal(body, '');

    await site.get('/');
    assert.equal(site.requests.length, 4);
});

void test('an unknown part and a second code that fits are fine', async (t) => {
    const site = await listening(t);
    const time = now(site);
    const header = `t=${time},v2=abc,v1=${'0'.repeat(64)},v1=${sign(time)}`;

    assert.equal((await call(site, header)).status, 204);
});

void test('a call that fails the check changes nothing', async (t) => {
    const site = await listening(t);
    await site.get('/');
    const time = now(site);
    const old = time - 301;
    const early = time + 301;

    for (const [header, body] of [
        [`t=${time},v1=${sign(time, BODY, 'another secret')}`],
        [`t=${old},v1=${sign(old)}`],
        [`t=${early},v1=${sign(early)}`],
        [`t=${time},v1=${sign(time)}`, `${BODY} `],
        [`t=${time}`],
        [`v1=${sign(time)}`],
        ['nonsense'],
        [''],
    ]) {
        const answer = await call(site, header, body);

        assert.equal(answer.status, 401, header);
        assert.equal(answer.body, '');
    }

    await site.get('/');
    assert.equal(site.requests.length, 2);
});

void test('a body over 64 KB is refused', async (t) => {
    const site = await listening(t);

    assert.equal((await call(site, 'x', 'a'.repeat(65_537))).status, 413);
    assert.equal((await call(site, 'x', 'a'.repeat(65_536))).status, 401);
});

void test('without a secret the address does not exist', async (t) => {
    const site = await website(t, { pages: [home] });

    assert.equal((await call(site, 'x')).status, 404);
    assert.equal((await site.get('/webhook')).status, 404);
});

void test('only POST is taken', async (t) => {
    const site = await listening(t);
    const { status, headers } = await site.get('/webhook');

    assert.equal(status, 405);
    assert.equal(headers.get('allow'), 'POST');
});
