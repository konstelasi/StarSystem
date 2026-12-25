import { getSchema } from '@tiptap/core';
import type { JSONContent } from '@tiptap/core';
import { DOMParser, DOMSerializer } from '@tiptap/pm/model';
import type { Node, Schema } from '@tiptap/pm/model';
import { EditorState } from '@tiptap/pm/state';
import { fixTables } from '@tiptap/pm/tables';
import { extensions } from '@/fields/editors/richText/extensions';

/**
 * Reads HTML into the editor's document and writes it back, and tells
 * whether anything was lost on the way. The editor shows a text formatted
 * only when nothing was, so markup it doesn't know is never dropped unseen.
 */
export type CheckedHtml = {
    /** What the editor would open. */
    content: JSONContent;
    /** What the editor would give back if nobody changed anything. */
    output: string;
    /** Whether that is equivalent to the HTML that went in. */
    same: boolean;
    /** What would be missing, in words. Empty when `same` is true. */
    lost: string[];
};

let cachedSchema: Schema | undefined;
const schema = () => (cachedSchema ??= getSchema(extensions));

export function checkHtml(html: string): CheckedHtml {
    // Parsing moves some elements around, so it gets a copy of its own.
    let doc = DOMParser.fromSchema(schema()).parse(fragment(html));
    // The editor repairs uneven tables at the first keystroke. Doing it now
    // makes the comparison see it.
    doc = fixTables(EditorState.create({ doc }))?.doc ?? doc;

    const output = toHtml(doc);
    const same =
        !PAGE_TAGS.test(html) &&
        JSON.stringify(canonical(fragment(html))) ===
            JSON.stringify(canonical(fragment(output)));

    return {
        content: doc.toJSON() as JSONContent,
        output,
        same,
        lost: same ? [] : whatIsLost(html, output),
    };
}

/** The HTML for a document of the editor. An empty one gives ''. */
export function toHtml(doc: Node): string {
    const page = document.implementation.createHTMLDocument('');
    const root = page.createElement('div');
    root.append(
        DOMSerializer.fromSchema(doc.type.schema).serializeFragment(
            doc.content,
            { document: page },
        ),
    );
    tidy(root);

    return root.innerHTML;
}

/** Parsed the way a browser does, without running or loading anything. */
function fragment(html: string): DocumentFragment {
    const template = document.createElement('template');
    template.innerHTML = html;

    return template.content;
}

/** Tags a browser's parser drops inside a page without a trace. */
const PAGE_TAGS = /<(?:!doctype|\/?(?:html|head|body))\b/i;

/**
 * The editor keeps a paragraph inside every list item and cell. People and
 * other systems write `<li>Milk</li>`, so that is what comes out.
 */
function tidy(root: HTMLElement) {
    for (const holder of root.querySelectorAll('li, td, th, figure')) {
        const first = holder.firstElementChild;
        const paragraphs = [...holder.children].filter(
            (child) => child.localName === 'p',
        );

        if (
            first?.localName === 'p' &&
            paragraphs.length === 1 &&
            (holder.childElementCount === 1 ||
                holder.localName === 'li' ||
                holder.localName === 'figure')
        ) {
            first.replaceWith(...first.childNodes);
        }
    }

    for (const table of root.querySelectorAll('table')) {
        const rows = [...table.querySelectorAll('tr')].filter(
            (row) => row.closest('table') === table,
        );
        const heading = rows.slice(0, headingRows(rows));

        if (heading.length > 0) {
            const head = table.ownerDocument.createElement('thead');
            head.append(...heading);
            table.prepend(head);
        }
    }

    // The editor keeps an empty line at the end to type on.
    while (
        root.lastElementChild?.localName === 'p' &&
        !root.lastElementChild.hasChildNodes()
    ) {
        root.lastElementChild.remove();
    }
}

/** How many rows at the top hold only heading cells, and belong in a thead. */
function headingRows(rows: Element[]): number {
    const isHeading = (row: Element) =>
        row.childElementCount > 0 &&
        [...row.children].every((cell) => cell.localName === 'th');
    let count = 0;

    while (count < rows.length && isHeading(rows[count])) {
        count++;
    }

    // A cell can't reach from the thead into the body.
    const reaches = rows
        .slice(0, count)
        .some((row, index) =>
            [...row.children].some(
                (cell) =>
                    index + Number(cell.getAttribute('rowspan') ?? 1) > count,
            ),
        );

    return count === rows.length || reaches ? 0 : count;
}

const BLOCKS = new Set(
    (
        'address article aside blockquote center dd details dialog div dl dt fieldset figcaption figure footer form ' +
        'h1 h2 h3 h4 h5 h6 header hr li main nav ol p pre section summary table tbody td tfoot th thead tr ul ' +
        'caption colgroup col'
    ).split(' '),
);

/** Two spellings of one thing. */
const SPELLINGS: Record<string, string> = {
    b: 'strong',
    i: 'em',
    strike: 's',
    del: 's',
};

/** Attributes that say what a browser assumes without them. */
const DEFAULTS = new Set(['start=1', 'colspan=1', 'rowspan=1']);

type Run = { text: string; marks: string };
type Block = [name: string, attributes: string[], content: Block[] | Run[]];

/**
 * The same shape for equivalent HTML. Loose text in a list item, a cell or
 * the page counts as a paragraph, the order of nested marks doesn't matter,
 * and neither does spacing a browser wouldn't show.
 */
function canonical(parent: ParentNode, marks: string[] = []): Block[] {
    const blocks: Block[] = [];
    let runs: Run[] = [];

    const flush = () => {
        const content = collapse(runs);

        if (content.length > 0) {
            blocks.push(['p', [], content]);
        }

        runs = [];
    };

    const visit = (node: ChildNode, around: string[]) => {
        if (node.nodeType === 3) {
            runs.push(run(node.nodeValue ?? '', around));

            return;
        }

        if (node.nodeType !== 1) {
            runs.push(leaf(`#${node.nodeName} ${node.nodeValue}`, around));

            return;
        }

        const element = node as Element;

        if (BLOCKS.has(element.localName)) {
            flush();
            blocks.push(...block(element, around));

            return;
        }

        const name = SPELLINGS[element.localName] ?? element.localName;
        const attributes = attributesOf(element);

        if (!element.hasChildNodes() || name === 'template') {
            // An empty <strong> shows nothing. An empty <a id> is an anchor.
            if (attributes.length > 0 || !MARKS.has(name)) {
                runs.push(leaf(`${name} ${attributes.join(' ')}`, around));
            }

            return;
        }

        const inner =
            name === 'span' && attributes.length === 0
                ? around
                : [...around, [name, ...attributes].join(' ')];

        element.childNodes.forEach((child) => visit(child, inner));
    };

    parent.childNodes.forEach((node) => visit(node, marks));
    flush();

    return blocks;
}

const MARKS = new Set(['strong', 'em', 's', 'u', 'sup', 'sub', 'code', 'span']);

function block(element: Element, marks: string[]): Block[] {
    const attributes = attributesOf(element);

    if (element.localName === 'table') {
        return [['table', attributes, tableRows(element, marks)]];
    }

    if (element.localName === 'pre') {
        return [['pre', attributes, preformatted(element, marks)]];
    }

    const content = canonical(element, marks);

    return element.localName === 'p' && attributes.length === 0
        ? content
        : [[element.localName, attributes, content]];
}

function tableRows(table: Element, marks: string[]): Block[] {
    const rows = [...table.querySelectorAll('tr')].filter(
        (row) => row.closest('table') === table,
    );
    const heading = headingRows(rows);
    const others = [...table.children].flatMap((child) =>
        ['thead', 'tbody', 'tfoot'].includes(child.localName)
            ? [
                  ...(attributesOf(child).length > 0
                      ? [[child.localName, attributesOf(child), []] as Block]
                      : []),
                  ...[...child.childNodes].filter((part) => !isRow(part)),
              ]
            : isRow(child)
              ? []
              : [child],
    );

    return [
        ...others.flatMap((other) => {
            if (Array.isArray(other)) {
                return [other];
            }

            const holder = document.createElement('div');
            holder.append(other.cloneNode(true));

            return canonical(holder, marks);
        }),
        ...rows.map((row, index): Block => {
            const part = row.parentElement?.localName;
            const place =
                index < heading || part === 'thead'
                    ? 'head'
                    : part === 'tfoot'
                      ? 'foot'
                      : 'body';

            return [`tr ${place}`, attributesOf(row), canonical(row, marks)];
        }),
    ];
}

const isRow = (node: ChildNode) =>
    node.nodeType === 1 && (node as Element).localName === 'tr';

/** Spaces and line breaks count here, and `<pre>` equals `<pre><code>`. */
function preformatted(element: Element, marks: string[]): Run[] {
    const runs: Run[] = [];
    const only = element.childNodes.length === 1 ? element.firstChild : null;
    const code = only as Element | null;
    const holder =
        code?.nodeType === 1 &&
        code.localName === 'code' &&
        attributesOf(code).every((item) => /^class=language-\S+$/.test(item))
            ? code
            : element;

    if (holder !== element && attributesOf(holder).length > 0) {
        runs.push(leaf(attributesOf(holder)[0], marks));
    }

    const visit = (node: ChildNode, around: string[]) => {
        if (node.nodeType === 3) {
            runs.push(run(node.nodeValue ?? '', around));
        } else if (node.nodeType !== 1) {
            runs.push(leaf(`#${node.nodeName} ${node.nodeValue}`, around));
        } else if ((node as Element).localName === 'br') {
            runs.push(run('\n', around));
        } else {
            const inner = node as Element;
            const mark = [
                SPELLINGS[inner.localName] ?? inner.localName,
                ...attributesOf(inner),
            ].join(' ');

            if (inner.hasChildNodes()) {
                inner.childNodes.forEach((child) =>
                    visit(child, [...around, mark]),
                );
            } else {
                runs.push(leaf(mark, around));
            }
        }
    };

    holder.childNodes.forEach((node) => visit(node, marks));

    return merge(runs);
}

const attributesOf = (element: Element) =>
    [...element.attributes]
        .map((attribute) => `${attribute.name}=${attribute.value}`)
        .filter((attribute) => !DEFAULTS.has(attribute))
        .sort();

const run = (text: string, marks: string[]): Run => ({
    text,
    marks: [...new Set(marks)].sort().join('|'),
});

/** Something that isn't text. The first character can't occur in HTML. */
const leaf = (name: string, marks: string[]): Run =>
    run(`\u0000${name}`, marks);
const isLeaf = (item: Run | undefined) => item?.text.startsWith('\u0000');
const isBreak = (item: Run | undefined) => item?.text === '\u0000br ';

/** Joins neighbours with the same marks. */
function merge(runs: Run[]): Run[] {
    const merged: Run[] = [];

    for (const item of runs) {
        const last = merged.at(-1);

        if (item.text === '') {
            continue;
        }

        if (
            last !== undefined &&
            last.marks === item.marks &&
            !isLeaf(last) &&
            !isLeaf(item)
        ) {
            last.text += item.text;
        } else {
            merged.push({ ...item });
        }
    }

    return merged;
}

/** Leaves the spaces a browser would show, which is one between two words. */
function collapse(runs: Run[]): Run[] {
    const kept: Run[] = [];

    for (const item of runs) {
        if (isLeaf(item)) {
            kept.push({ ...item });

            continue;
        }

        const last = kept.at(-1);
        let text = item.text.replace(/[ \t\n\r\f]+/g, ' ');

        if (
            last === undefined ||
            isBreak(last) ||
            (!isLeaf(last) && last.text.endsWith(' '))
        ) {
            text = text.replace(/^ /, '');
        }

        if (text !== '') {
            kept.push({ ...item, text });
        }
    }

    kept.forEach((item, index) => {
        const next = kept[index + 1];

        if (!isLeaf(item) && (next === undefined || isBreak(next))) {
            item.text = item.text.replace(/ $/, '');
        }
    });

    return merge(kept);
}

const WORDS: Record<string, string> = {
    '#comment': 'hidden comments',
    iframe: 'embedded frames, such as videos',
    video: 'videos',
    audio: 'sound players',
    script: 'scripts',
    style: 'style sheets',
    form: 'forms',
    input: 'forms',
    button: 'buttons',
    svg: 'drawings',
    caption: 'table captions',
    tfoot: 'table footers',
    thead: 'table headings',
    col: 'column widths',
    colgroup: 'column widths',
    img: 'pictures',
    a: 'links',
    '@class': 'style classes',
    '@style': 'colours, sizes and other styles',
    '@id': 'names that links can point to',
};

/** At most this many are named, so the message stays readable. */
const MOST_NAMED = 5;

function whatIsLost(html: string, output: string): string[] {
    const before = inventory(fragment(html));
    const after = inventory(fragment(output));
    const lost = new Set<string>();

    if (PAGE_TAGS.test(html)) {
        lost.add('the page around the text');
    }

    for (const [name, count] of before.counts) {
        if (count > (after.counts.get(name) ?? 0)) {
            lost.add(
                WORDS[name] ??
                    (name.startsWith('@')
                        ? `the "${name.slice(1)}" attribute`
                        : `the <${name}> tag`),
            );
        }
    }

    if (before.text !== after.text) {
        lost.add('some of the words');
    }

    if (lost.size === 0) {
        return ['the way some parts are nested'];
    }

    const named = [...lost];

    return named.length > MOST_NAMED
        ? [...named.slice(0, MOST_NAMED - 1), 'other markup']
        : named;
}

function inventory(root: DocumentFragment) {
    const counts = new Map<string, number>();
    const add = (name: string) => counts.set(name, (counts.get(name) ?? 0) + 1);

    const visit = (node: ChildNode) => {
        if (node.nodeType === 8) {
            add('#comment');
        } else if (node.nodeType === 1) {
            const element = node as Element;

            // Paragraphs and table bodies are implied, and a plain span says
            // nothing.
            if (
                !['p', 'tbody'].includes(element.localName) &&
                (element.localName !== 'span' || element.attributes.length > 0)
            ) {
                add(SPELLINGS[element.localName] ?? element.localName);
            }

            for (const attribute of element.attributes) {
                if (!DEFAULTS.has(`${attribute.name}=${attribute.value}`)) {
                    add(`@${attribute.name}`);
                }
            }

            element.childNodes.forEach(visit);
        }
    };

    root.childNodes.forEach(visit);

    return { counts, text: (root.textContent ?? '').replace(/\s+/g, '') };
}
