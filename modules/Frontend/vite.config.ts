import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vite-plus';
import { starsystemModule } from '../../resources/js/module-kit/vite';

// Builds the Site page into dist, which the module serves as it is. Hosts
// never build anything, so a release carries these files.
export default defineConfig({
    plugins: [starsystemModule(), vue()],
    publicDir: false,
    build: {
        outDir: fileURLToPath(new URL('./dist', import.meta.url)),
        emptyOutDir: true,
        lib: {
            entry: fileURLToPath(
                new URL('./resources/js/site.ts', import.meta.url),
            ),
            formats: ['es'],
            fileName: () => 'site.js',
            cssFileName: 'site',
        },
    },
});
