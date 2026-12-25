/**
 * The saved page shown beside the form of an entry: what the browser remembers
 * of it, how it fits its column, and what is done to the page in the frame.
 * The page is on the same address as the admin, so it can be reached.
 */

export type Width = 'phone' | 'computer';

export type Choice = { open: boolean; width: Width };

/** How wide the page is drawn, in its own pixels. */
export const PAGE_WIDTHS: Record<Width, number> = {
    phone: 390,
    computer: 1280,
};

const KEY = 'starsystem.beside';

/** What was chosen last. A browser may refuse to keep or hand out anything. */
export function readChoice(storage?: Pick<Storage, 'getItem'>): Choice {
    try {
        const kept = JSON.parse(
            (storage ?? window.localStorage).getItem(KEY) ?? 'null',
        ) as Partial<Choice> | null;

        return {
            open: kept?.open === true,
            width: kept?.width === 'phone' ? 'phone' : 'computer',
        };
    } catch {
        return { open: false, width: 'computer' };
    }
}

export function keepChoice(
    choice: Choice,
    storage?: Pick<Storage, 'setItem'>,
): void {
    try {
        (storage ?? window.localStorage).setItem(KEY, JSON.stringify(choice));
    } catch {
        // Not remembering it is all that is lost.
    }
}

/**
 * Where a page of `page` pixels goes in a box: shrunk when it is wider than
 * the box, and centred when it is narrower. The height is the page's own, so
 * that it fills the box once shrunk.
 */
export function fit(box: { width: number; height: number }, page: number) {
    const scale = box.width > 0 ? Math.min(1, box.width / page) : 1;

    return {
        scale,
        left: Math.max(0, (box.width - page * scale) / 2),
        height: box.height / scale,
    };
}

/**
 * Stops the links and forms of the framed page, so a click can't leave the
 * form with changes that aren't saved, and reports a click on a block. A
 * question still opens.
 */
export function holdStill(doc: Document, clicked: (id: string) => void): void {
    const stop = (event: Event) => {
        // The framed page has its own Element, so instanceof would say no.
        const target = event.target as Element | null;
        // A question may open. Nothing else in the page may act.
        const opens =
            event.type === 'click' &&
            target?.closest?.('summary') &&
            !target.closest('a, button');

        if (!opens) {
            event.preventDefault();
        }

        if (event.type !== 'click') {
            return;
        }

        const block = target?.closest?.('[id^="block-"]');

        if (block) {
            clicked(block.id.slice('block-'.length));
        }
    };

    doc.addEventListener('click', stop, true);
    doc.addEventListener('submit', stop, true);
}

const outlined = new WeakMap<HTMLElement, ReturnType<typeof setTimeout>>();

/**
 * Outlines a block of the framed page for a second, and first scrolls to its
 * middle when asked. A block taller than the page shows from its top. The page
 * scrolls itself, since scrollIntoView would move the form around it too.
 */
export function showBlock(win: Window, id: string, scroll: boolean): void {
    const block = win.document.getElementById(`block-${id}`);

    if (block === null) {
        return;
    }

    // Opened before it is measured, so the answer is scrolled into view too.
    block.querySelector('details')?.setAttribute('open', '');

    if (scroll) {
        const { top, height } = block.getBoundingClientRect();

        win.scrollTo({
            top:
                win.scrollY + top - Math.max(0, (win.innerHeight - height) / 2),
        });
    }

    clearTimeout(outlined.get(block));
    block.style.outline = '2px solid currentColor';
    block.style.outlineOffset = '4px';
    outlined.set(
        block,
        setTimeout(() => {
            block.style.outline = '';
            block.style.outlineOffset = '';
        }, 1000),
    );
}

/** The row of a block on the form that holds this element, if one does. */
export function blockRow(target: EventTarget | null): HTMLElement | null {
    return (
        (target as Element | null)?.closest?.<HTMLElement>('[data-block-id]') ??
        null
    );
}
