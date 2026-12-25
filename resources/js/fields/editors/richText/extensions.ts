import { Mark, mergeAttributes, Node } from '@tiptap/core';
import type { Extensions } from '@tiptap/core';
import { Code } from '@tiptap/extension-code';
import { Image } from '@tiptap/extension-image';
import { Link } from '@tiptap/extension-link';
import {
    Table,
    TableCell,
    TableHeader,
    TableRow,
} from '@tiptap/extension-table';
import { NodeSelection } from '@tiptap/pm/state';
import type { EditorState } from '@tiptap/pm/state';
import type { EditorView } from '@tiptap/pm/view';
import { StarterKit } from '@tiptap/starter-kit';

/** An attribute kept as written. Tiptap would turn "1.50" into a number. */
const asWritten = (name: string) => ({
    default: null,
    parseHTML: (element: HTMLElement) => element.getAttribute(name),
});

/** The same schemes the PHP HtmlCleaner lets through, and relative addresses. */
export function isSafeAddress(address: string): boolean {
    // Browsers skip these characters, so "java\nscript:" is a script.
    // oxlint-disable-next-line no-control-regex
    const compact = address.replace(/[\u0000-\u0020]/g, '');
    const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(compact)?.[1].toLowerCase();

    return (
        scheme === undefined ||
        ['http', 'https', 'mailto', 'tel'].includes(scheme)
    );
}

const SafeLink = Link.extend({
    addAttributes() {
        return {
            href: asWritten('href'),
            title: asWritten('title'),
            target: asWritten('target'),
            rel: asWritten('rel'),
        };
    },
}).configure({
    openOnClick: false,
    defaultProtocol: 'https',
    HTMLAttributes: { target: null, rel: null, class: null },
    isAllowedUri: (address) => isSafeAddress(address),
});

/** Code that can also be a link or bold, as in many technical posts. */
const CombinableCode = Code.extend({ excludes: '' });

const Picture = Image.extend({
    addAttributes() {
        return Object.fromEntries(
            ['src', 'alt', 'title', 'width', 'height', 'loading'].map(
                (name) => [name, asWritten(name)],
            ),
        );
    },

    // Deleting a captioned picture takes its frame and caption along.
    addKeyboardShortcuts() {
        const remove = () => removePictureFrame(this.editor);

        return { Backspace: remove, Delete: remove };
    },
}).configure({ inline: true });

/** The wrapper WordPress puts round a picture, a table or a pull quote. */
const Figure = Node.create({
    name: 'figure',
    group: 'block',
    content: 'block+ figcaption?',
    defining: true,

    parseHTML: () => [{ tag: 'figure' }],
    renderHTML: () => ['figure', 0],

    // A caption is one line, so Enter goes on below the picture.
    addKeyboardShortcuts() {
        return {
            Enter: () => {
                const { $from, empty } = this.editor.state.selection;
                const depth = $from.depth - 1;

                if (
                    !empty ||
                    depth < 1 ||
                    $from.node(depth).type !== this.type ||
                    !$from.parent.isTextblock
                ) {
                    return false;
                }

                const after = $from.after(depth);

                return this.editor
                    .chain()
                    .insertContentAt(after, { type: 'paragraph' })
                    .setTextSelection(after + 1)
                    .scrollIntoView()
                    .run();
            },
        };
    },
});

const Figcaption = Node.create({
    name: 'figcaption',
    content: 'inline*',
    isolating: true,
    parseHTML: () => [{ tag: 'figcaption' }],
    renderHTML: () => ['figcaption', 0],
});

/** Kept when they are there. The toolbar has no button for them. */
const Superscript = Mark.create({
    name: 'superscript',
    parseHTML: () => [{ tag: 'sup' }],
    renderHTML: () => ['sup', 0],
});

const Subscript = Mark.create({
    name: 'subscript',
    parseHTML: () => [{ tag: 'sub' }],
    renderHTML: () => ['sub', 0],
});

/** Without Tiptap's column widths, which the cleaner would take out. */
const PlainTable = Table.extend({
    renderHTML: () => ['table', ['tbody', 0]],
});

const span = (name: string) => ({
    default: 1,
    parseHTML: (element: HTMLElement) =>
        Math.max(1, Number.parseInt(element.getAttribute(name) ?? '1', 10)) ||
        1,
    renderHTML: (attributes: Record<string, unknown>) =>
        attributes[name] === 1 ? {} : { [name]: attributes[name] },
});

// prosemirror-tables reads `colwidth`, so it has to exist.
const cellAttributes = () => ({
    colspan: span('colspan'),
    rowspan: span('rowspan'),
    colwidth: { default: null, rendered: false, parseHTML: () => null },
});

const Cell = TableCell.extend({
    addAttributes: cellAttributes,
    renderHTML: ({ HTMLAttributes }) => [
        'td',
        mergeAttributes(HTMLAttributes),
        0,
    ],
});

const HeaderCell = TableHeader.extend({
    addAttributes: () => ({ ...cellAttributes(), scope: asWritten('scope') }),
    renderHTML: ({ HTMLAttributes }) => [
        'th',
        mergeAttributes(HTMLAttributes),
        0,
    ],
});

/** Everything the editor can hold. The list decides what opens formatted. */
export const extensions: Extensions = [
    StarterKit.configure({
        link: false,
        code: false,
        dropcursor: { color: 'var(--ring)', width: 2 },
    }),
    SafeLink,
    CombinableCode,
    Picture,
    Figure,
    Figcaption,
    Superscript,
    Subscript,
    PlainTable,
    TableRow,
    Cell,
    HeaderCell,
];

/**
 * Deletes the figure round the selected picture when nothing but the
 * picture and its caption is in it. Returns false when there is none.
 */
export function removePictureFrame(editor: {
    state: EditorState;
    view: EditorView;
}): boolean {
    const { selection, tr } = editor.state;

    if (
        !(selection instanceof NodeSelection) ||
        selection.node.type.name !== 'image'
    ) {
        return false;
    }

    const { $from } = selection;
    const depth = $from.depth - 1;
    const figure = depth > 0 ? $from.node(depth) : null;

    if (
        figure?.type.name !== 'figure' ||
        $from.parent.childCount !== 1 ||
        figure.childCount -
            (figure.lastChild?.type.name === 'figcaption' ? 1 : 0) !==
            1
    ) {
        return false;
    }

    editor.view.dispatch(
        tr.delete($from.before(depth), $from.after(depth)).scrollIntoView(),
    );

    return true;
}
