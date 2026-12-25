import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { ask, AskError } from './ask';

/** The error of one request answered by a fake fetch. */
async function failureOf(fetch: () => Promise<Response>): Promise<AskError> {
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', fetch);

    return ask('/somewhere', {}).then(
        () => expect.unreachable(),
        (error: AskError) => error,
    );
}

const answered = (status: number, body = '{}') =>
    failureOf(() => Promise.resolve(new Response(body, { status })));

afterEach(() => vi.unstubAllGlobals());

describe('ask', () => {
    it('does not tell someone whose session ended to reload', async () => {
        for (const status of [401, 419]) {
            const error = await answered(status);

            expect(error.message).toBe(
                'Your session expired. Sign in again in another tab, then come back here and try again.',
            );
            expect(error.unanswered).toBe(false);
        }
    });

    it('knows when the request may have been carried out', async () => {
        const dropped = await failureOf(() => Promise.reject(new TypeError()));

        expect(dropped.unanswered).toBe(true);
        // Cut off in the middle, or given up on by a server in front.
        expect((await answered(200, '{"url":')).unanswered).toBe(true);
        expect((await answered(504)).unanswered).toBe(true);
        expect((await answered(500)).unanswered).toBe(false);
    });
});
