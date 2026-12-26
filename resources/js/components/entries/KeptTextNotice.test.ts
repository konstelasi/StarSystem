// @vitest-environment page
import { expect, test } from 'vite-plus/test';
import { createApp, h } from 'vue';
import KeptTextNotice from '@/components/entries/KeptTextNotice.vue';

/** What the notice says and offers, with its spaces evened out. */
function shown(props: Record<string, unknown>) {
    const root = document.createElement('div');
    const app = createApp({
        render: () =>
            h(KeptTextNotice, { at: 0, labels: ['Title'], ...props } as never),
    });
    app.mount(root);

    const even = (text: string | null) =>
        (text ?? '').replace(/\s+/g, ' ').trim();
    const all = even(root.textContent);
    const buttons = [...root.querySelectorAll('button')].map((button) =>
        even(button.textContent),
    );
    app.unmount();

    return { all, buttons };
}

test('words another text took the place of are named as a choice of two', () => {
    const { all, buttons } = shown({ replaced: true, replacesTyped: true });

    expect(all).toContain('The text you replaced is still here');
    expect(all).toContain(
        'This is what Title held before you put other text back. Using it swaps the two, and keeping what is in the form throws this one away.',
    );
    expect(buttons).toEqual(['Use it instead', "Keep what's in the form"]);
});

test.each([
    { replacesTyped: true },
    // Nothing in the form would be lost, so there is nothing to swap.
    { replaced: true },
])('any other text is put back or thrown away: %o', (props) => {
    const { all, buttons } = shown(props);

    expect(all).toContain("You have text here that wasn't saved");
    expect(buttons).toEqual(['Put it back', 'Throw it away']);
});
