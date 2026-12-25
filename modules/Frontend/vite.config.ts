import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vite-plus';
import { starsystemModule } from '../../resources/js/module-kit/vite';

// Builds the Site page and the link beside an entry into dist, which the module
// serves as it is. Hosts never build anything, so a release carries these files.
export default defineConfig({
    plugins: [starsystemModule(), vue()],
    publicDir: false,
    build: {
        outDir: fileURLToPath(new URL('./dist', import.meta.url)),
        emptyOutDir: true,
        lib: {
            entry: {
                site: fileURLToPath(
                    new URL('./resources/js/site.ts', import.meta.url),
                ),
                link: fileURLToPath(
                    new URL('./resources/js/link.ts', import.meta.url),
                ),
            },
            formats: ['es'],
            fileName: (_, name) => `${name}.js`,
            cssFileName: 'site',
        },
    },
});
