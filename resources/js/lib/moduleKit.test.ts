import { describe, expect, it, vi } from 'vite-plus/test';
import { UI_NAMES, UI_VERSION } from '@/module-kit/names';
import { installModuleKit } from './moduleKit';

// The kit and the hooks write to window as they load, before any test runs.
vi.hoisted(() => vi.stubGlobal('window', {}));

// Inertia expects a browser as it loads, and only its two names matter here.
vi.mock('@inertiajs/vue3', () => ({ Head: {}, Link: {}, useForm: () => ({}) }));

describe('installModuleKit', () => {
    it('hands over exactly the names in the contract', () => {
        installModuleKit();

        const { ui, inertia, uiVersion } = window.StarSystem!;

        expect(Object.keys(ui!).sort()).toEqual([...UI_NAMES].sort());
        expect(Object.values(ui!).every((value) => value !== undefined)).toBe(
            true,
        );
        expect(Object.keys(inertia!)).toEqual(['Head', 'useForm']);
        expect(uiVersion).toBe(UI_VERSION);
    });
});
