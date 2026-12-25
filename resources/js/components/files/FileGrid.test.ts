// @vitest-environment page
import { expect, test } from 'vite-plus/test';
import { createApp, h } from 'vue';
import FileGrid from '@/components/files/FileGrid.vue';
import type { StoredFile } from '@/types/files';

const file = {
    uuid: 'a',
    name: 'bread.pdf',
    kind: 'document',
    mime: 'application/pdf',
    extension: 'pdf',
    size: 10,
    createdAt: '2026-12-25T10:00:00+00:00',
} as StoredFile;

test('a file in the list is chosen and opened through a button', () => {
    const heard: string[] = [];
    const root = document.createElement('div');
    const app = createApp({
        render: () =>
            h(FileGrid, {
                files: [file],
                view: 'list',
                selected: [],
                onSelect: () => heard.push('select'),
                onOpen: () => heard.push('open'),
            }),
    });
    app.mount(root);

    const button = root.querySelector('button')!;
    expect(button.textContent?.trim()).toBe('bread.pdf');
    expect(button.getAttribute('aria-pressed')).toBe('false');

    button.click();
    button.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
    );

    expect(heard).toEqual(['select', 'open']);
    app.unmount();
});
