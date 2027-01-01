import assert from 'node:assert/strict';
import test from 'node:test';

import { link } from '../html.js';
import { entry, file, website } from './stand-in.js';

const BAD = '<script>alert(1)</script>"\'';

void test('every plain value is escaped', async (t) => {
    const block = (type, data) => ({ id: type, type, data });
    const picture = file('a.png', { alt: BAD, url: BAD });
    const page = entry(1, {
        address: 'home',
        title: BAD,
        in_menu: true,
        body: [
            block('hero', { title: BAD, text: BAD }),
            block('picture', { picture, caption: BAD }),
            block('quote', { text: BAD, name: BAD, about: BAD }),
            block('question', { question: BAD, answer: null }),
        ],
    });
    const story = entry(2, { address: BAD, title: BAD, summary: BAD });
    const site = await website(t, { pages: [page], news: [story] });

    for (const path of ['/', '/news']) {
        const { body } = await site.get(path);

        assert.doesNotMatch(body, /<script>|alert\(1\)<\/script>"/, path);
        assert.match(body, /&lt;script&gt;/);
    }
});

void test('only addresses that are safe become a link', () => {
    for (const address of [
        'https://example.com/a',
        'http://example.com',
        'mailto:hello@example.com',
        'tel:+62274123456',
        '/contact',
    ]) {
        assert.equal(link(address), address);
    }

    for (const address of [
        'javascript:alert(1)',
        ' javascript:alert(1)',
        'data:text/html,x',
        '//evil.example',
        '/\\evil.example',
        '/\t/evil.example',
        'contact',
        null,
    ]) {
        assert.equal(link(address), null, String(address));
    }
});

void test('every page carries the security headers', async (t) => {
    const site = await website(t);

    for (const path of ['/news', '/nothing']) {
        const { headers } = await site.get(path);
        const policy = headers.get('content-security-policy');

        assert.match(policy, /default-src 'none'/);
        assert.ok(policy.includes(`img-src 'self' https: ${site.starsystem};`));
        assert.match(policy, /frame-ancestors 'none'/);
        assert.equal(headers.get('x-content-type-options'), 'nosniff');
        assert.equal(headers.get('referrer-policy'), 'no-referrer');
    }
});

void test('an address that starts with two slashes stays a path', async (t) => {
    const site = await website(t);

    assert.equal((await site.get('//evil.example')).status, 404);
});
