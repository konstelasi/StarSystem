// @vitest-environment page
import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test';
import { createApp, h, nextTick } from 'vue';
import MediaPage from '@/pages/admin/files/Index.vue';
import type { StoredFile, UploadLimits } from '@/types/files';

const picture = (uuid: string): StoredFile => ({
    uuid,
    name: `${uuid}.jpg`,
    folder: '',
    mime: 'image/jpeg',
    kind: 'image',
    extension: 'jpg',
    size: 10,
    width: 1,
    height: 1,
    alt: null,
    sha256: uuid,
    url: `https://site.test/${uuid}.jpg`,
    thumbnail: null,
    uploadedBy: null,
    createdAt: '2026-12-25T10:00:00+00:00',
    updatedAt: '2026-12-25T10:00:00+00:00',
    deletedAt: null,
});

const uploads = vi.hoisted(() => ({
    finish: (() => {}) as (file: StoredFile) => void,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { render: () => null },
    router: { on: () => () => {} },
}));
vi.mock('@/composables/useAbilities', () => ({
    useAbilities: () => ({ can: () => true }),
}));
vi.mock('@/composables/useFileUploads', async () => {
    const { ref } = await import('vue');

    return {
        useFileUploads: (_: unknown, done: (file: StoredFile) => void) => {
            uploads.finish = done;

            return { items: ref([]), busy: ref(false) };
        },
    };
});
vi.mock('@/composables/useFileBrowser', async () => {
    const { ref } = await import('vue');

    return {
        useFileBrowser: () => ({
            folder: ref(''),
            search: ref(''),
            searching: ref(false),
            files: ref([picture('bread'), picture('cake')]),
            folders: ref([]),
            subfolders: ref([]),
            loading: ref(false),
            cursor: ref(null),
            error: ref(null),
            limits: ref(null),
            load: async () => {},
            upsert: () => {},
            remove: () => {},
            addFolder: () => {},
        }),
    };
});
vi.mock('@/lib/files', async (original) => ({
    ...(await original<typeof import('@/lib/files')>()),
    fileUses: async () => ({ total: 0, entries: [], trashDays: 30 }),
}));
vi.mock('@/components/ai/DescribePicture.vue', () => ({
    default: { render: () => null },
}));
vi.mock('@/components/PageHeader.vue', () => ({
    default: { render: () => null },
}));
vi.mock('@/components/PageBody.vue', async () => {
    const { h: create } = await import('vue');

    return {
        default: {
            setup:
                (
                    _: unknown,
                    { slots }: { slots: { default?: () => unknown } },
                ) =>
                () =>
                    create('div', slots.default?.() as never),
        },
    };
});

let wide = true;
let close = () => {};

beforeEach(() => {
    wide = true;
    window.matchMedia = ((query: string) => ({
        matches: wide,
        media: query,
        addEventListener: () => {},
        removeEventListener: () => {},
    })) as never;
});

afterEach(() => {
    close();
    vi.restoreAllMocks();
});

function open() {
    const root = document.createElement('div');
    document.body.append(root);

    const app = createApp({
        render: () =>
            h(MediaPage, {
                limits: {
                    canDetectTypes: true,
                    maxFileSize: '2 MB',
                    bindingSetting: 'files.max_size',
                } as UploadLimits,
            }),
    });
    app.mount(root);
    close = () => {
        app.unmount();
        root.remove();
    };
}

const tile = (name: string) =>
    document.querySelector<HTMLButtonElement>(`button[title="${name}.jpg"]`)!;

const altText = () => document.querySelector<HTMLTextAreaElement>('#file-alt');

const title = () => document.querySelector('aside h2')?.textContent;

async function type(text: string) {
    altText()!.value = text;
    altText()!.dispatchEvent(new Event('input'));
    await nextTick();
}

async function press(element: HTMLElement) {
    element.click();
    await nextTick();
}

test('a finished upload opens its file only when none is open', async () => {
    open();
    uploads.finish(picture('pie'));
    await nextTick();
    expect(title()).toBe('pie.jpg');

    await press(tile('bread'));
    await type('A loaf');
    uploads.finish(picture('tart'));
    await nextTick();

    expect(title()).toBe('bread.jpg');
    expect(altText()!.value).toBe('A loaf');
});

test('typed text is dropped only after the person agrees', async () => {
    open();
    await press(tile('bread'));
    await type('A loaf');

    const ask = vi.fn(() => false);
    window.confirm = ask;
    await press(tile('cake'));
    await press(
        document.querySelector<HTMLElement>('[aria-label="Close details"]')!,
    );

    expect(ask).toHaveBeenCalledTimes(2);
    expect(altText()!.value).toBe('A loaf');

    window.confirm = () => true;
    await press(tile('cake'));
    expect(title()).toBe('cake.jpg');
    expect(altText()!.value).toBe('');
});

const sheet = () => document.querySelector<HTMLElement>('[role="dialog"]');

test('on a small screen the details slide over the grid when asked for', async () => {
    wide = false;
    open();
    uploads.finish(picture('pie'));
    await nextTick();
    expect(title()).toBeUndefined();

    await press(tile('bread'));
    await vi.waitFor(() => expect(sheet()).not.toBeNull());
    expect(sheet()!.querySelector('aside h2')?.textContent).toBe('bread.jpg');

    await type('A loaf');
    window.confirm = () => false;
    const shut = [...sheet()!.querySelectorAll('button')].find(
        (button) => button.textContent?.trim() === 'Close',
    )!;
    await press(shut);
    expect(altText()!.value).toBe('A loaf');

    window.confirm = () => true;
    await press(shut);
    await vi.waitFor(() => expect(sheet()).toBeNull());
});
