import assert from 'node:assert/strict';
import test from 'node:test';

import { entry, file, website } from './stand-in.js';

const block = (type, data) => ({ id: type, type, data });

async function drawn(t, body) {
    const page = entry(1, { address: 'home', title: 'The title', body });
    const site = await website(t, { pages: [page] });

    return (await site.get('/')).body.replace(/\s+/g, ' ');
}

const headings = (body) => body.match(/<h1>.*?<\/h1>/g);

void test('every block type of the core is shown', async (t) => {
    const body = await drawn(t, [
        block('hero', {
            title: 'Fresh bread',
            text: 'Every day\nfrom seven',
            picture: file('hero.png'),
            button_text: 'Visit us',
            button_link: '/contact',
        }),
        block('text', {
            body: '<p><img src="/files/1/a.png"><a href="/files/2/b.pdf">b</a></p>',
        }),
        block('picture', {
            picture: file('one.png', { alt: null, width: null }),
            caption: 'The oven',
        }),
        block('picture_text', {
            picture: file('two.png'),
            title: 'Our flour',
            text: '<p>Local.</p>',
            side: 'right',
        }),
        block('gallery', {
            pictures: [file('three.png'), file('four.png')],
            caption: 'The shop',
        }),
        block('quote', { text: 'So good', name: 'Ana', about: 'a neighbour' }),
        block('question', { question: 'Open Sunday?', answer: '<p>No.</p>' }),
    ]);

    assert.deepEqual(headings(body), ['<h1>Fresh bread</h1>']);
    assert.match(body, /<a class="button" href="\/contact">Visit us<\/a>/);
    assert.match(body, /src="http:\/\/localhost:\d+\/files\/1\/a\.png"/);
    assert.match(body, /href="http:\/\/localhost:\d+\/files\/2\/b\.pdf"/);
    assert.match(body, /one\.png" alt="" loading="lazy"/);
    assert.match(body, /<section class="beside right">/);
    assert.match(body, /<h2>Our flour<\/h2>/);
    assert.match(body, /three\.png[\s\S]*four\.png[\s\S]*The shop/);
    assert.match(body, /<figcaption>Ana, a neighbour<\/figcaption>/);
    assert.match(body, /<h2>Open Sunday\?<\/h2>/);
});

void test('a missing picture leaves no empty box', async (t) => {
    const body = await drawn(t, [
        block('picture', { picture: null, caption: 'Gone' }),
        block('gallery', { pictures: [], caption: 'Gone too' }),
        block('picture_text', {
            picture: null,
            title: null,
            text: '<p>Still here.</p>',
            side: null,
        }),
        block('hero', { title: 'Second', picture: null, button_text: 'Go' }),
    ]);

    assert.doesNotMatch(body, /<img|<figure|Gone|class="button"/);
    assert.match(body, /<section class="beside left">/);
    assert.match(body, /Still here\./);
    assert.deepEqual(headings(body), ['<h1>The title</h1>']);
    assert.match(body, /<h2>Second<\/h2>/);
});

void test('a block this website does not know is left out', async (t) => {
    const body = await drawn(t, [
        block('frontend.newest', { heading: 'Newest' }),
        block('constructor', {}),
        block('gone.type', null),
    ]);

    assert.match(body, /<main><h1>The title<\/h1>\s*<\/main>/);
});
