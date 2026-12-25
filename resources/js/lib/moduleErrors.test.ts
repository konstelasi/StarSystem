import { describe, expect, it } from 'vite-plus/test';
import { fromAnAction } from './moduleErrors';

// Vue says in words where an error came from, and in a build only a number.
const build = (code: number) =>
    `https://vuejs.org/error-reference/#runtime-${code}`;

describe('fromAnAction', () => {
    it('knows a press, a component event and a watcher', () => {
        for (const info of [
            'native event handler',
            'component event handler',
            'watcher callback',
            build(3),
            build(5),
            build(6),
        ]) {
            expect(fromAnAction(info), info).toBe(true);
        }
    });

    it('leaves what breaks the drawing', () => {
        for (const info of [
            'setup function',
            'render function',
            'watcher getter',
            'mounted hook',
            'component update',
            build(0),
            build(1),
            build(2),
            build(13),
            build(15),
        ]) {
            expect(fromAnAction(info), info).toBe(false);
        }
    });
});
