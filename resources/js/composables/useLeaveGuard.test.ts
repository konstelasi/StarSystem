// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { createApp, ref } from 'vue';
import { leavesPage, useLeaveGuard } from '@/composables/useLeaveGuard';

type Before = (event: { detail: { visit: unknown } }) => unknown;

const listeners = vi.hoisted(() => new Map<string, unknown>());

vi.mock('@inertiajs/vue3', () => ({
    router: {
        on: (name: string, listener: unknown) => {
            listeners.set(name, listener);

            return () => {};
        },
    },
}));

const visit = {
    method: 'get',
    only: [] as string[],
    except: [] as string[],
    prefetch: false,
};

test('a plain link to another page leaves it', () => {
    expect(leavesPage(visit)).toBe(true);
});

test('saving or submitting stays on the page', () => {
    expect(leavesPage({ ...visit, method: 'post' })).toBe(false);
    expect(leavesPage({ ...visit, method: 'delete' })).toBe(false);
});

test('a partial reload, such as the badge poll, stays on the page', () => {
    expect(leavesPage({ ...visit, only: ['states'] })).toBe(false);
    expect(leavesPage({ ...visit, except: ['schema'] })).toBe(false);
});

test('a hover prefetch never asks', () => {
    expect(leavesPage({ ...visit, prefetch: true })).toBe(false);
});

test('the page hears that the person chose to leave, and only then', () => {
    const left = vi.fn();
    const confirm = vi.fn(() => false);
    window.confirm = confirm;

    const app = createApp({
        setup() {
            useLeaveGuard(ref(true), 'Leave?', left);

            return () => null;
        },
    });
    app.mount(document.createElement('div'));

    const before = listeners.get('before') as Before;
    const back = () =>
        window.dispatchEvent(new window.PopStateEvent('popstate'));

    before({ detail: { visit } });
    back();
    expect(left).not.toHaveBeenCalled();

    confirm.mockReturnValue(true);
    before({ detail: { visit } });
    expect(left).toHaveBeenCalledTimes(1);

    back();
    expect(left).toHaveBeenCalledTimes(2);
    app.unmount();
});
