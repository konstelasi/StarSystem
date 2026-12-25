// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import {
    blockRow,
    fit,
    holdStill,
    keepChoice,
    readChoice,
    showBlock,
} from './beside';

const holding = (value: string | null) => ({ getItem: () => value });

test('a stored choice is read back', () => {
    let kept = '';
    keepChoice(
        { open: true, width: 'phone' },
        { setItem: (_, value) => (kept = value) },
    );

    expect(readChoice(holding(kept))).toEqual({ open: true, width: 'phone' });
});

test('anything else reads as closed and computer wide', () => {
    const closed = { open: false, width: 'computer' };

    for (const value of [null, '', 'not json', 'null', '{"open":"yes"}']) {
        expect(readChoice(holding(value))).toEqual(closed);
    }

    const refusing = () => {
        throw new Error('blocked');
    };

    expect(readChoice({ getItem: refusing })).toEqual(closed);
    expect(() =>
        keepChoice({ open: true, width: 'phone' }, { setItem: refusing }),
    ).not.toThrow();
});

test('a wide page is shrunk into the column and a narrow one centred', () => {
    expect(fit({ width: 640, height: 500 }, 1280)).toEqual({
        scale: 0.5,
        left: 0,
        height: 1000,
    });
    expect(fit({ width: 640, height: 500 }, 390)).toEqual({
        scale: 1,
        left: 125,
        height: 500,
    });
    // Before the column is measured.
    expect(fit({ width: 0, height: 0 }, 1280).scale).toBe(1);
});

function framed(html: string): Document {
    const page = document.implementation.createHTMLDocument();
    page.body.innerHTML = html;

    return page;
}

test('links and forms do nothing, and a click names its block', () => {
    const page = framed(
        '<a id="menu" href="/about">About</a><div id="block-k3f9a2c1"><a href="/contact"><b>Visit</b></a></div><form></form>',
    );
    const clicked = vi.fn();
    holdStill(page, clicked);

    const press = (selector: string, type = 'click') => {
        const event = new window.Event(type, {
            bubbles: true,
            cancelable: true,
        });
        page.querySelector(selector)?.dispatchEvent(event);

        return event.defaultPrevented;
    };

    expect(press('#menu')).toBe(true);
    expect(press('form', 'submit')).toBe(true);
    expect(clicked).not.toHaveBeenCalled();

    expect(press('b')).toBe(true);
    expect(clicked).toHaveBeenCalledWith('k3f9a2c1');
});

test('a question opens on a click, and a link inside its title stays still', () => {
    const page = framed(
        '<div id="block-k3f9a2c1"><details><summary><b>Do you deliver?</b> <a href="/more">More</a></summary><p>Yes.</p></details></div>',
    );
    const clicked = vi.fn();
    holdStill(page, clicked);

    const press = (selector: string) => {
        const event = new window.Event('click', {
            bubbles: true,
            cancelable: true,
        });
        page.querySelector(selector)?.dispatchEvent(event);

        return event.defaultPrevented;
    };

    expect(press('b')).toBe(false);
    expect(clicked).toHaveBeenCalledWith('k3f9a2c1');
    expect(press('a')).toBe(true);
});

test('showing a block opens its question', () => {
    const page = framed(
        '<div id="block-k3f9a2c1"><details><summary>Do you deliver?</summary></details></div>',
    );
    const view = { document: page } as unknown as Window;

    showBlock(view, 'k3f9a2c1', false);

    expect(page.querySelector('details')?.hasAttribute('open')).toBe(true);
});

test('a block is scrolled to and outlined for a second', () => {
    vi.useFakeTimers();
    const page = framed('<div id="block-k3f9a2c1"></div>');
    const block = page.querySelector('div') as HTMLElement;
    block.getBoundingClientRect = () => ({ top: 900, height: 200 }) as DOMRect;
    const scrollTo = vi.fn();
    const view = {
        document: page,
        scrollY: 100,
        innerHeight: 600,
        scrollTo,
    } as unknown as Window;

    showBlock(view, 'k3f9a2c1', true);

    expect(scrollTo).toHaveBeenCalledWith({ top: 800 });
    expect(block.style.outline).not.toBe('');

    vi.advanceTimersByTime(1000);
    expect(block.style.outline).toBe('');

    // Clicked in the page, so it is in view already.
    showBlock(view, 'k3f9a2c1', false);
    showBlock(view, 'gone', true);
    expect(scrollTo).toHaveBeenCalledTimes(1);
    vi.useRealTimers();
});

test('the row of a block is found from an input inside it', () => {
    document.body.innerHTML =
        '<ul><li data-block-id="k3f9a2c1"><input></li></ul><input id="other">';

    expect(blockRow(document.querySelector('input'))?.dataset.blockId).toBe(
        'k3f9a2c1',
    );
    expect(blockRow(document.getElementById('other'))).toBeNull();
    expect(blockRow(null)).toBeNull();
});
