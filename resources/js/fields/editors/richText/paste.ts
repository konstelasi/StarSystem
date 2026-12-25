import { isSafeAddress } from '@/fields/editors/richText/extensions';

/**
 * Turns what Word, Google Docs and other pages put on the clipboard into
 * plain HTML. Both write formatting as styles, and Word writes its lists as
 * paragraphs. The editor drops the classes and styles that are left over.
 */
export function cleanPastedHtml(html: string): string {
    // Copied inside the editor, so there is nothing to clean.
    if (html.includes('data-pm-slice')) {
        return html;
    }

    const page = new DOMParser().parseFromString(html, 'text/html');
    const body = page.body;
    const fromWord = /class="?Mso|urn:schemas-microsoft-com/i.test(html);

    removeComments(body);
    body.querySelectorAll(
        'style, script, meta, link, title, xml, noscript, iframe, object',
    ).forEach((element) => element.remove());

    wordLists(body);

    // Google Docs puts the whole text in a <b> that isn't bold.
    body.querySelectorAll('b, strong').forEach((element) => {
        const weight = (element as HTMLElement).style.fontWeight;

        if (weight === 'normal' || weight === '400') {
            element.replaceWith(...element.childNodes);
        }
    });

    body.querySelectorAll<HTMLElement>('span, font').forEach(styleToTags);

    // Word's own tags, such as <o:p>.
    body.querySelectorAll('*').forEach((element) => {
        if (element.localName.includes(':')) {
            element.replaceWith(...element.childNodes);
        }
    });

    // Google Docs separates its paragraphs with line breaks.
    body.querySelectorAll('br').forEach((element) => {
        if (element.parentElement === body && besideBlock(element)) {
            element.remove();
        }
    });

    if (fromWord) {
        body.querySelectorAll('p').forEach((element) => {
            if (
                (element.textContent ?? '').trim() === '' &&
                element.querySelector('img, br') === null
            ) {
                element.remove();
            }
        });
    }

    body.querySelectorAll('a').forEach((element) => {
        element.removeAttribute('target');
        element.removeAttribute('rel');

        // Word marks its headings with empty anchors.
        if (!element.hasAttribute('href')) {
            element.replaceWith(...element.childNodes);
        }
    });

    body.querySelectorAll('img').forEach((element) => {
        if (!isStorable(element.getAttribute('src') ?? '')) {
            element.remove();
        }
    });

    return body.innerHTML;
}

/** Whether pasted HTML holds a picture that only exists on the clipboard. */
export function hasLocalPicture(html: string): boolean {
    const page = new DOMParser().parseFromString(html, 'text/html');

    return [...page.querySelectorAll('img')].some(
        (element) => !isStorable(element.getAttribute('src') ?? ''),
    );
}

const isStorable = (source: string) => source !== '' && isSafeAddress(source);

function removeComments(root: Node) {
    [...root.childNodes].forEach((node) => {
        if (node.nodeType === 8) {
            node.remove();
        } else {
            removeComments(node);
        }
    });
}

const BLOCK =
    'p, h1, h2, h3, h4, h5, h6, ul, ol, table, blockquote, pre, div, hr';

const besideBlock = (element: Element) =>
    [element.previousElementSibling, element.nextElementSibling].some(
        (sibling) => sibling?.matches(BLOCK),
    );

/** Formatting written as a style becomes the tag that means the same. */
function styleToTags(element: HTMLElement) {
    const style = element.style;
    const decoration = `${style.textDecoration} ${style.textDecorationLine}`;
    const tags = [
        /^(bold|bolder|[6-9]00)$/.test(style.fontWeight) ? 'strong' : null,
        style.fontStyle === 'italic' ? 'em' : null,
        decoration.includes('line-through') ? 's' : null,
        // The underline of a link is the browser's own.
        decoration.includes('underline') &&
        element.closest('a') === null &&
        element.querySelector('a') === null
            ? 'u'
            : null,
        style.verticalAlign === 'super' ? 'sup' : null,
        style.verticalAlign === 'sub' ? 'sub' : null,
    ].filter((tag) => tag !== null);

    // A heading is bold by itself.
    const wanted =
        element.closest('h1, h2, h3, h4, h5, h6') === null
            ? tags
            : tags.filter((tag) => tag !== 'strong');

    let content: Node[] = [...element.childNodes];

    for (const tag of wanted) {
        const wrapper = element.ownerDocument.createElement(tag);
        wrapper.append(...content);
        content = [wrapper];
    }

    element.replaceWith(...content);
}

type WordItem = { element: HTMLElement; level: number; ordered: boolean };

function wordItem(element: Element | null): WordItem | null {
    // Browsers drop unknown styles, so the attribute is read as text.
    const level = /mso-list:[^;"]*\blevel(\d+)/i.exec(
        element?.getAttribute('style') ?? '',
    );

    if (element === null || element.localName !== 'p' || level === null) {
        return null;
    }

    const marker = [...element.querySelectorAll('span')].find((span) =>
        /mso-list:\s*ignore/i.test(span.getAttribute('style') ?? ''),
    );

    return {
        element: element as HTMLElement,
        level: Number(level[1]),
        ordered: /^\s*\(?[0-9a-z]{1,5}[.)]/i.test(marker?.textContent ?? ''),
    };
}

/** Word writes a list as paragraphs with a level and a typed bullet. */
function wordLists(body: HTMLElement) {
    const starts = [...body.querySelectorAll('p')].filter(
        (paragraph) =>
            wordItem(paragraph) !== null &&
            wordItem(paragraph.previousElementSibling) === null,
    );

    for (const start of starts) {
        const items: WordItem[] = [];

        for (
            let item = wordItem(start);
            item !== null;
            item = wordItem(item.element.nextElementSibling)
        ) {
            items.push(item);
        }

        const open: { level: number; list: HTMLElement }[] = [];
        const lists: HTMLElement[] = [];

        for (const item of items) {
            while (
                open.length > 0 &&
                open[open.length - 1].level > item.level
            ) {
                open.pop();
            }

            const name = item.ordered ? 'ol' : 'ul';
            let current = open.at(-1);

            if (
                current?.level === item.level &&
                current.list.localName !== name
            ) {
                open.pop();
                current = undefined;
            }

            if (current === undefined || current.level < item.level) {
                const list = body.ownerDocument.createElement(name);
                const parent = open.at(-1)?.list.lastElementChild;

                if (parent) {
                    parent.append(list);
                } else {
                    lists.push(list);
                }

                current = { level: item.level, list };
                open.push(current);
            }

            item.element.querySelectorAll('span').forEach((span) => {
                if (
                    /mso-list:\s*ignore/i.test(span.getAttribute('style') ?? '')
                ) {
                    span.remove();
                }
            });

            const entry = body.ownerDocument.createElement('li');
            entry.append(...item.element.childNodes);
            current.list.append(entry);
        }

        start.before(...lists);
        items.forEach((item) => item.element.remove());
    }
}
