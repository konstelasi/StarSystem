// @vitest-environment page
import { afterEach, expect, test, vi } from 'vite-plus/test';
import { createApp, h } from 'vue';
import StartPages from './StartPages.vue';

let close = () => {};

afterEach(() => {
    close();
    vi.unstubAllGlobals();
});

/** The part on a page, with the server's answers in the order it is asked. */
function open(...answers: unknown[]) {
    vi.stubGlobal('fetch', () =>
        Promise.resolve(new Response(JSON.stringify(answers.shift()))),
    );

    const element = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(StartPages, { plan_url: '/a', page_url: '/b', save_url: '/c' }),
    });
    app.mount(element);
    close = () => {
        app.unmount();
        element.remove();
    };

    const find = <T extends HTMLElement>(selector: string, at = 0) =>
        element.querySelectorAll<T>(selector)[at];
    const press = (label: string) => {
        const button = [...element.querySelectorAll('button')].find(
            (one) => one.textContent?.trim() === label,
        )!;
        button.focus();
        button.click();
    };
    const said = () => find('[aria-live]').textContent;

    return { find, press, said };
}

const proposed = (title: string, exists = false) => ({
    kind: 'new',
    title,
    purpose: '',
    fills: false,
    exists,
});
const written = { blocks: [], read: [], gaps: false };

test('the keyboard stays in place and what happened is said', async () => {
    const { find, press, said } = open(
        { pages: [proposed('About', true), proposed('A'), proposed('B')] },
        written,
        written,
        { url: '/entry', published: false },
    );
    const area = find<HTMLTextAreaElement>('textarea');
    area.value = 'We bake.';
    area.dispatchEvent(new window.Event('input'));
    await vi.waitFor(() =>
        expect(find('button').matches(':enabled')).toBe(true),
    );

    press('Propose pages');
    await vi.waitFor(() => expect(document.activeElement).toBe(find('h3')));
    // A page the site already has is for the person to tick.
    expect(find('[role="checkbox"]').getAttribute('aria-checked')).toBe(
        'false',
    );

    press('Write these pages');
    await vi.waitFor(() => expect(said()).toContain('Writing is finished.'));
    expect(document.activeElement).toBe(find('h3'));

    press('Save as a draft');
    await vi.waitFor(() => expect(said()).toBe('A is saved as a draft.'));
    await vi.waitFor(() => expect(document.activeElement).toBe(find('h4')));

    press('Leave out');
    await vi.waitFor(() => expect(document.activeElement).toBe(find('h4', 1)));
    expect(said()).toBe('B is left out.');
});
