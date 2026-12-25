// @ts-expect-error jsdom comes without types
import { JSDOM } from 'jsdom';
import { populateGlobal } from 'vite-plus/test/runtime';
import type { Environment } from 'vite-plus/test/runtime';

/**
 * A page without a browser, for tests of components and of code that reads
 * HTML. A test file asks for it in its first line, with
 * `// @vitest-environment page`.
 */
export default <Environment>{
    name: 'page',
    // Compiles components for a browser and not for a server.
    viteEnvironment: 'client',

    setup(global) {
        const { window } = new JSDOM('<!doctype html><body></body>', {
            url: 'https://site.test/',
            pretendToBeVisual: true,
        });

        // jsdom has no layout, and the text editor asks where things are.
        window.Range.prototype.getClientRects = () => [] as never;
        window.Range.prototype.getBoundingClientRect = () =>
            new window.DOMRect() as DOMRect;

        const { keys, originals } = populateGlobal(global, window, {
            bindFunctions: true,
        });

        return {
            teardown() {
                keys.forEach((key) => delete global[key]);
                originals.forEach((value, key) => (global[key] = value));
                window.close();
            },
        };
    },
};
