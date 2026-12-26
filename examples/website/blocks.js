// One function for each block type a page can be built from.

import { html, link, richText } from './html.js';

export function picture(file) {
    if (!file) {
        return null;
    }

    const size =
        file.width &&
        file.height &&
        html` width="${file.width}" height="${file.height}"`;

    return html`<img
        src="${file.url}"
        alt="${file.alt ?? ''}"
        ${size}
        loading="lazy"
    />`;
}

function hero(data, { first }) {
    const href = link(data.button_link);
    const title = first
        ? html`<h1>${data.title}</h1>`
        : html`<h2>${data.title}</h2>`;

    return html`<section class="hero">
        ${picture(data.picture)} ${data.title && title}
        ${data.text && html`<p class="lines">${data.text}</p>`}
        ${
            data.button_text &&
            href &&
            html`<p>
                <a class="button" href="${href}">${data.button_text}</a>
            </p>`
        }
    </section>`;
}

function text(data, { starsystem }) {
    return html`<section>${richText(data.body, starsystem)}</section>`;
}

function onePicture(data) {
    if (!data.picture) {
        return null;
    }

    return html`<figure>
        ${picture(data.picture)}
        ${data.caption && html`<figcaption>${data.caption}</figcaption>`}
    </figure>`;
}

function pictureText(data, { starsystem }) {
    const side = data.side === 'right' ? 'right' : 'left';

    return html`<section class="beside ${side}">
        ${picture(data.picture)}
        <div>
            ${data.title && html`<h2>${data.title}</h2>`}
            ${richText(data.text, starsystem)}
        </div>
    </section>`;
}

function gallery(data) {
    if (!data.pictures?.length) {
        return null;
    }

    return html`<figure>
        <div class="gallery">${data.pictures.map(picture)}</div>
        ${data.caption && html`<figcaption>${data.caption}</figcaption>`}
    </figure>`;
}

function quote(data) {
    const by = [data.name, data.about].filter(Boolean).join(', ');

    return html`<figure class="quote">
        <blockquote><p class="lines">${data.text}</p></blockquote>
        ${by && html`<figcaption>${by}</figcaption>`}
    </figure>`;
}

function question(data, { starsystem }) {
    return html`<section>
        <h2>${data.question}</h2>
        ${richText(data.answer, starsystem)}
    </section>`;
}

// A Map, so that a type called "constructor" finds nothing.
const TYPES = new Map([
    ['hero', hero],
    ['text', text],
    ['picture', onePicture],
    ['picture_text', pictureText],
    ['gallery', gallery],
    ['quote', quote],
    ['question', question],
]);

// A visitor doesn't see a block this website can't show. A preview names it,
// so that you notice and add a function for it above.
export function blocks(list, { starsystem, preview }) {
    return (list ?? []).map((block, position) => {
        const draw = TYPES.get(block.type);

        if (draw && block.data) {
            return draw(block.data, { starsystem, first: position === 0 });
        }

        return (
            preview &&
            html`<p class="missing">
                This website can't show a block of the type "${block.type}" yet.
            </p>`
        );
    });
}
