// @vitest-environment page
import { expect, test, vi } from 'vite-plus/test';
import { computed, createApp, defineComponent, h, nextTick, ref } from 'vue';
import { provideEntryForm } from '@/components/entries/entryFormContext';
import FileField from '@/fields/file.vue';
import type { FieldSpecJson } from '@/types/schema';

vi.mock('@/components/files/FilePicker.vue', async () => {
    const { h: create } = await import('vue');

    // Stands in for the dialog, with one file to choose.
    return {
        default: {
            emits: ['select'],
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
                            class: 'pick',
                            onClick: () =>
                                emit(
                                    'select',
                                    ['known', 'gone', 'new'],
                                    [
                                        {
                                            uuid: 'new',
                                            name: 'cake.pdf',
                                            kind: 'document',
                                            extension: 'pdf',
                                        },
                                    ],
                                ),
                        },
                        'Pick',
                    ),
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
    expect(labels()[0]).toBe('Remove bread.jpg');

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
