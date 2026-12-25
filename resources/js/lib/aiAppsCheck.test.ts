import { describe, expect, it } from 'vite-plus/test';
import { checkAddress } from '@/lib/aiAppsCheck';

const address = 'https://bakery.example/api/mcp';

/** A site that gives these answers in turn, and what it was asked. */
function site(...answers: [number, unknown][]) {
    const asked: [string, RequestInit | undefined][] = [];

    const send = (async (url: string, init?: RequestInit) => {
        asked.push([url, init]);
        const [status, body] = answers.shift()!;

        return new Response(
            typeof body === 'string' ? body : JSON.stringify(body),
            { status },
        );
    }) as typeof fetch;

    return { send, asked };
}

const refusal = (code: string) => ({ error: { code: -32001, data: { code } } });

describe('checkAddress', () => {
    it('finds nothing wrong when the made-up key is refused', async () => {
        const { send, asked } = site(
            [200, { resource: address }],
            [401, refusal('key_invalid')],
        );

        expect(await checkAddress(address, true, send)).toBeNull();
        expect(asked.map(([url]) => url)).toEqual([
            'https://bakery.example/.well-known/oauth-protected-resource/api/mcp',
            address,
        ]);
    });

    it('asks nothing over http', async () => {
        const { send, asked } = site();

        expect(await checkAddress(address, false, send)).toContain('https');
        expect(asked).toEqual([]);
    });

    it.each([
        [404, 'Not found'],
        [200, '<html></html>'],
        [200, { resource: 'https://other.example/api/mcp' }],
    ])('sees that the host keeps /.well-known/', async (status, body) => {
        const { send } = site([status, body]);

        expect(await checkAddress(address, true, send)).toContain(
            '/.well-known/',
        );
    });

    it('sees that the header was removed', async () => {
        const { send } = site(
            [200, { resource: address }],
            [401, refusal('key_required')],
        );

        expect(await checkAddress(address, true, send)).toContain(
            'Authorization',
        );
    });

    it('says what else came back', async () => {
        const { send } = site(
            [200, { resource: address }],
            [403, '<html>Blocked</html>'],
        );

        expect(await checkAddress(address, true, send)).toContain('403');
    });

    it('says that the site was out of reach', async () => {
        const send = (() =>
            Promise.reject(new TypeError('failed'))) as typeof fetch;

        expect(await checkAddress(address, true, send)).toContain('reach');
    });
});
