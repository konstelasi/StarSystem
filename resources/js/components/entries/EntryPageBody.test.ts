// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { createApp, h, nextTick } from 'vue';
import EntryPageBody from '@/components/entries/EntryPageBody.vue';

const { page } = await vi.hoisted(async () => {
    const { reactive } = await import('vue');

    return {
        page: reactive({
            props: { hookSlots: { entry_form: [] as object[] } },
        }),
    };
});

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));
vi.mock('@/components/HookSlot.vue', () => ({
    default: { render: () => 'A part' },
}));

test('the form stays as it is when a save adds the first part', async () => {
    const root = document.createElement('div');
    const app = createApp({
        render: () => h(EntryPageBody, () => h('input')),
    });
    app.mount(root);

    const input = root.querySelector('input');
    expect(input).not.toBeNull();
    expect(root.textContent).toBe('');

    page.props.hookSlots.entry_form.push({});
    await nextTick();

    expect(root.textContent).toBe('A part');
    expect(root.querySelector('input')).toBe(input);

    page.props.hookSlots.entry_form.pop();
    await nextTick();

    expect(root.textContent).toBe('');
    expect(root.querySelector('input')).toBe(input);
    app.unmount();
});

test('the column beside the form is 20rem unless a part asks for more', () => {
    const root = document.createElement('div');
    page.props.hookSlots.entry_form = [{}];
    const app = createApp({ render: () => h(EntryPageBody) });
    app.mount(root);

    expect(root.firstElementChild?.className).toContain(
        'var(--entry-beside,20rem)',
    );
    // Stretched, so a part can stay in view while the form scrolls.
    expect(root.querySelector('aside')?.className).toContain('lg:self-stretch');
    app.unmount();
    page.props.hookSlots.entry_form = [];
});
