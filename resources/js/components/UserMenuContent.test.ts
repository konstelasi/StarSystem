// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { createApp, h } from 'vue';
import UserMenuContent from '@/components/UserMenuContent.vue';
import { keep, kept } from '@/lib/keptText';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        router: { flushAll: () => {} },
        // Asks to start only when told to, as after the question on leaving.
        Link: defineComponent({
            emits: ['start'],
            setup:
                (_, { emit, slots }) =>
                () =>
                    h(
                        'button',
                        { onDblclick: () => emit('start') },
                        slots.default?.(),
                    ),
        }),
    };
});
vi.mock('@/components/ui/dropdown-menu', () => {
    const plain = {
        setup:
            (_: unknown, { slots }: { slots: { default?: () => unknown } }) =>
            () =>
                slots.default?.(),
    };

    return {
        DropdownMenuGroup: plain,
        DropdownMenuItem: plain,
        DropdownMenuLabel: plain,
        DropdownMenuSeparator: plain,
    };
});
vi.mock('@/components/UserInfo.vue', () => ({
    default: { render: () => null },
}));

const KEY = 'starsystem.kept.1.1.new';

test('kept text goes when signing out starts, not at the click', () => {
    keep(KEY, [
        { id: 'one', at: Date.now(), version: null, fields: {}, extra: {} },
    ]);

    const root = document.createElement('div');
    const app = createApp({
        render: () => h(UserMenuContent, { user: {} as never }),
    });
    app.mount(root);

    const button = root.querySelector('[data-test="logout-button"]')!;

    button.dispatchEvent(new MouseEvent('click'));
    expect(kept(KEY)).toHaveLength(1);

    button.dispatchEvent(new MouseEvent('dblclick'));
    expect(kept(KEY)).toEqual([]);
    app.unmount();
});
