// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { computed, createApp, defineComponent, h, nextTick, ref } from 'vue';
import { provideEntryForm } from '@/components/entries/entryFormContext';
import FileField from '@/fields/file.vue';
import type { FieldSpecJson } from '@/types/schema';

const listFiles = vi.hoisted(() => vi.fn(async () => ({ data: [] })));

vi.mock('@/lib/files', () => ({ listFiles }));

/** What the field last told the picker. */
const told = vi.hoisted(() => ({ accept: null as unknown }));

vi.mock('@/components/files/FileThumb.vue', async () => {
    const { h: create } = await import('vue');

    return {
        default: {
            props: ['file'],
            setup: (props: { file: { name: string } }) => () =>
                create('img', { alt: props.file.name }),
        },
    };
});

vi.mock('@/components/files/FilePicker.vue', async () => {
    const { h: create } = await import('vue');
    const added = {
        uuid: 'new',
        name: 'cake.pdf',
        kind: 'document',
        extension: 'pdf',
    };

    // Stands in for the dialog, with one file to choose.
    return {
        default: {
            props: ['accept'],
            emits: ['select'],
            setup:
                (
                    props: { accept?: string[] },
                    {
                        emit,
                        slots,
                    }: {
                        emit: (name: string, ...rest: unknown[]) => void;
                        slots: { trigger?: () => unknown };
                    },
                ) =>
                () => {
                    told.accept = props.accept;

                    return create('div', [
                        slots.trigger?.() as never,
                        create(
                            'button',
                            {
                                class: 'pick',
                                onClick: () =>
                                    emit(
                                        'select',
                                        ['known', 'gone', 'new'],
                                        [added],
                                    ),
                            },
                            'Pick',
                        ),
                    ]);
                },
        },
    };
});

const field = {
    uuid: 'f',
    key: 'photos',
    label: 'Photos',
    type: 'file',
    settings: { multiple: true },
} as unknown as FieldSpecJson;

test('a file field shows names, also after the field is built again', async () => {
    const value = ref<string[]>(['known', 'gone']);
    const shown = ref(true);
    const Field = defineComponent({
        setup() {
            return () =>
                shown.value
                    ? h(FileField, {
                          field,
                          modelValue: value.value,
                          'onUpdate:modelValue': (next: unknown) =>
                              (value.value = next as string[]),
                      })
                    : null;
        },
    });
    const root = document.createElement('div');
    const app = createApp(
        defineComponent({
            setup() {
                provideEntryForm({
                    links: computed(() => ({})),
                    files: computed(() => ({ known: 'bread.jpg' })),
                    errorsInside: computed(() => ({})),
                    firstError: computed(() => null),
                });

                return () => h(Field);
            },
        }),
    );
    app.mount(root);

    const names = () =>
        [...root.querySelectorAll('li')].map((li) => li.textContent?.trim());
    const labels = () =>
        [...root.querySelectorAll('li button')].map((button) =>
            button.getAttribute('aria-label'),
        );

    expect(names()).toEqual(['bread.jpg', "A file that isn't available"]);
    expect(labels()).toContain('Remove bread.jpg');

    root.querySelector<HTMLElement>('.pick')!.click();
    await nextTick();
    expect(names()[2]).toContain('cake.pdf');

    // As when its tab is closed and opened again.
    shown.value = false;
    await nextTick();
    shown.value = true;
    await nextTick();
    expect(names()[2]).toContain('cake.pdf');
    app.unmount();
});

/** A field on its own, with the value it last gave back. */
function mount(settings: Record<string, unknown>, held: string[]) {
    const value = ref<string[]>(held);
    const root = document.createElement('div');
    document.body.append(root);
    const app = createApp({
        render: () =>
            h(FileField, {
                field: { ...field, settings },
                modelValue: value.value,
                'onUpdate:modelValue': (next: unknown) =>
                    (value.value = next as string[]),
            }),
    });
    app.mount(root);

    return {
        root,
        value,
        done: () => {
            app.unmount();
            root.remove();
        },
    };
}

test('a picture chosen earlier is looked up once and drawn', async () => {
    listFiles.mockClear();
    listFiles.mockResolvedValueOnce({
        data: [{ uuid: 'abc', name: 'oven.jpg' }],
    } as never);

    const { root, done } = mount({ multiple: true }, ['ABC']);

    await vi.waitFor(() =>
        expect(root.querySelector('img')?.alt).toBe('oven.jpg'),
    );
    expect(listFiles).toHaveBeenCalledTimes(1);
    expect(listFiles).toHaveBeenCalledWith({ uuids: ['ABC'], perPage: 100 });

    done();
});

test('a refused lookup keeps the names', async () => {
    listFiles.mockClear();
    listFiles.mockRejectedValueOnce(new Error('refused'));

    const { root, done } = mount({ multiple: true }, ['abc']);
    await nextTick();
    await nextTick();

    expect(listFiles).toHaveBeenCalledTimes(1);
    expect(root.querySelector('li')?.textContent).toContain(
        "A file that isn't available",
    );

    done();
});

test('the picker is told when only pictures fit', () => {
    const pictures = mount({ accept: ['image/*'] }, []);

    expect(told.accept).toEqual(['image']);
    expect(pictures.root.textContent).toContain('Choose a picture');
    expect(pictures.root.textContent).not.toContain('Allowed');
    pictures.done();

    const papers = mount({ accept: ['application/pdf'] }, []);

    expect(told.accept).toBeUndefined();
    expect(papers.root.textContent).toContain('Allowed: application/pdf');
    papers.done();
});

test('a file can be moved later, and the cursor goes with it', async () => {
    const { root, value, done } = mount({ multiple: true }, ['a', 'b', 'c']);
    const button = (row: number, move: string) =>
        root
            .querySelectorAll('li')
            [row].querySelector<HTMLElement>(`[data-move="${move}"]`)!;

    // Nothing is earlier than the first.
    button(0, '-1').click();
    expect(value.value).toEqual(['a', 'b', 'c']);

    button(0, '1').click();
    await nextTick();
    await nextTick();

    expect(value.value).toEqual(['b', 'a', 'c']);
    expect(document.activeElement).toBe(button(1, '1'));
    expect(button(1, '1').getAttribute('aria-label')).toBe(
        "Move A file that isn't available later",
    );

    done();
});
