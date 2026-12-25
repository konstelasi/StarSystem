// @vitest-environment page
import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test';
import { createApp, h, nextTick, reactive } from 'vue';
import type { App } from 'vue';
import Updates from '@/pages/admin/Updates.vue';

const server = vi.hoisted(() => ({ step: vi.fn(), reload: vi.fn() }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { render: () => null },
        Link: { render: () => null },
        router: { reload: server.reload },
        useForm: (data: object) =>
            reactive({ ...data, errors: {}, processing: false }),
        useHttp: () => reactive({ processing: false, post: server.step }),
        usePage: () => ({ props: { errors: {} } }),
    };
});
vi.mock('@/components/DatabaseCopyCard.vue', () => ({
    default: { render: () => null },
}));

const running = {
    status: 'running',
    mode: 'update',
    step: 'download',
    from: '0.1.0',
    to: '0.2.0',
    waiting: null,
    error: null,
    failed_step: null,
    rollback_error: null,
    started_at: '2026-01-01T00:00:00Z',
    finished_at: null,
};

let app: App;
let root: HTMLElement;

const open = () => {
    const props = reactive({
        current: '0.1.0',
        latest: {
            release: {
                version: '0.2.0',
                published_at: null,
                notes_url: null,
            },
            error: null,
            warning: null,
            checkedAt: null,
        },
        available: true,
        incompatible: [],
        composerModules: {},
        state: null as object | null,
        steps: { update: ['download'], rollback: ['restore'] },
    });

    root = document.createElement('div');
    app = createApp({ render: () => h(Updates as never, props) });
    app.mount(root);

    return props;
};

// Lets the answers that are already waiting be read.
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

beforeEach(() => {
    server.step.mockReset();
    server.reload.mockReset();
});
afterEach(() => app.unmount());

test('an update that starts while the page is open is driven at once', async () => {
    server.step.mockResolvedValue({
        state: { ...running, status: 'done', step: null },
        busy: false,
    });
    const props = open();
    expect(server.step).not.toHaveBeenCalled();

    // What the redirect after pressing Update leaves on the same page.
    props.state = { ...running };
    await nextTick();
    await settle();

    expect(server.step).toHaveBeenCalledTimes(1);
    expect(server.reload).toHaveBeenCalledTimes(1);
});

test('only one request for a step is out at a time', async () => {
    let answer: (value: object) => void = () => {};
    server.step.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const props = open();

    props.state = { ...running };
    await nextTick();
    props.state = { ...running };
    await nextTick();

    expect(server.step).toHaveBeenCalledTimes(1);
    answer({ state: { ...running, status: 'done' }, busy: false });
    await settle();
});

test('leaving the page stops the steps and reloads nothing', async () => {
    let answer: (value: object) => void = () => {};
    server.step.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const props = open();
    props.state = { ...running };
    await nextTick();

    app.unmount();
    answer({ state: { ...running }, busy: false });
    await settle();

    expect(server.step).toHaveBeenCalledTimes(1);
    expect(server.reload).not.toHaveBeenCalled();

    // For the tidying after each test.
    app = createApp({ render: () => null });
    app.mount(document.createElement('div'));
});
