// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { createApp, h, nextTick } from 'vue';
import FilePicker from '@/components/files/FilePicker.vue';

const add = vi.hoisted(() => vi.fn());

vi.mock('@/composables/useAbilities', () => ({
    useAbilities: () => ({ can: () => true }),
}));
vi.mock('@/composables/useFileUploads', async () => {
    const { ref } = await import('vue');

    return {
        useFileUploads: () => ({ items: ref([]), busy: ref(false), add }),
    };
});
vi.mock('@/composables/useFileBrowser', async () => {
    const { ref } = await import('vue');

    return {
        useFileBrowser: () => ({
            folder: ref(''),
            search: ref(''),
            searching: ref(false),
            files: ref([]),
            subfolders: ref([]),
            loading: ref(false),
            cursor: ref(null),
            error: ref(null),
            limits: ref(null),
            load: async () => {},
            upsert: () => {},
        }),
    };
});
vi.mock('@/components/files/FileDropzone.vue', async () => {
    const { h: create } = await import('vue');

    // Stands in for a drop of two files.
    return {
        default: {
            emits: ['files'],
            setup:
                (
                    _: unknown,
                    {
                        emit,
                    }: { emit: (name: string, ...rest: unknown[]) => void },
                ) =>
                () =>
                    create(
                        'button',
                        {
                            class: 'drop',
                            onClick: () =>
                                emit('files', [
                                    new File(['a'], 'IMG_2041.HEIC'),
                                    new File(['b'], 'menu.pdf', {
                                        type: 'application/pdf',
                                    }),
                                ]),
                        },
                        'Drop',
                    ),
        },
    };
});
vi.mock('@/components/ui/dialog', async () => {
    const { h: create } = await import('vue');
    const plain = {
        setup:
            (_: unknown, { slots }: { slots: { default?: () => unknown } }) =>
            () =>
                create('div', slots.default?.() as never),
    };

    return {
        Dialog: plain,
        DialogContent: plain,
        DialogDescription: plain,
        DialogFooter: plain,
        DialogHeader: plain,
        DialogTitle: plain,
        DialogTrigger: plain,
    };
});

test('a picker for pictures takes a HEIC that has no type', async () => {
    const root = document.createElement('div');
    const app = createApp({
        render: () => h(FilePicker, { accept: ['image'], multiple: true }),
    });
    app.mount(root);

    root.querySelector<HTMLButtonElement>('.drop')!.click();
    await nextTick();

    expect(add.mock.calls[0][0].map((file: File) => file.name)).toEqual([
        'IMG_2041.HEIC',
    ]);
    expect(root.textContent).toContain('Some files were skipped.');
    app.unmount();
});
