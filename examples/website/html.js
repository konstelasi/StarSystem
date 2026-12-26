// Builds HTML in which every value is escaped unless it is HTML already.

class Html {
    constructor(text) {
        this.text = text;
    }

    toString() {
        return this.text;
    }
}

const ENTITIES = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
};

function escaped(value) {
    if (value instanceof Html) {
        return value.text;
    }

    if (Array.isArray(value)) {
        return value.map(escaped).join('');
    }

    if (value === null || value === undefined || value === false) {
        return '';
    }

    return String(value).replace(/[&<>"']/g, (found) => ENTITIES[found]);
}

export function html(strings, ...values) {
    return new Html(
        strings.reduce((text, part, i) => text + escaped(values[i - 1]) + part),
    );
}

// Rich text is the one value that goes into a page as HTML. StarSystem has
// cleaned it, so nothing in it can run. Its files come without a domain.
export function richText(value, starsystem) {
    if (!value) {
        return null;
    }

    const whole = value.replace(
        / (src|href)="\/files\//g,
        ` $1="${starsystem}/files/`,
    );

    return new Html(`<div class="rich">${whole}</div>`);
}

// The address when it is safe to link to, else null. A second slash or a
// backslash would lead to another website, and browsers drop tabs and line
// breaks before they look.
export function link(address) {
    const safe = /^(https?:|mailto:|tel:|\/(?![/\\]))/i;

    return typeof address === 'string' &&
        safe.test(address) &&
        !/\p{Cc}/u.test(address)
        ? address
        : null;
}
