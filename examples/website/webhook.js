// StarSystem calls this when public content changes, so the cache is emptied.

import { createHmac, timingSafeEqual } from 'node:crypto';

const MOST_BYTES = 64 * 1024;

// The body as it arrived, or null when it is too large to be a call.
function rawBody(request) {
    return new Promise((resolve, reject) => {
        const chunks = [];
        let size = 0;

        const take = (chunk) => {
            size += chunk.length;

            if (size > MOST_BYTES) {
                request.off('data', take).pause();
                resolve(null);

                return;
            }

            chunks.push(chunk);
        };

        request.on('data', take);
        request.on('end', () => resolve(Buffer.concat(chunks)));
        request.on('error', reject);
    });
}

// The header reads t=1798192800,v1=…, and may get more parts later.
function genuine(body, header = '', secret, now) {
    const parts = header.split(',').map((part) => part.trim().split('='));
    const time = parts.find(([name]) => name === 't')?.[1] ?? '';

    // An old call may be a copy that somebody sends again.
    if (!/^\d+$/.test(time) || Math.abs(now / 1000 - Number(time)) > 300) {
        return false;
    }

    // The bytes are signed, so the body isn't decoded first.
    const expected = createHmac('sha256', secret)
        .update(`${time}.`)
        .update(body)
        .digest();

    return parts.some(
        ([name, code]) =>
            name === 'v1' &&
            /^[0-9a-f]{64}$/.test(code) &&
            timingSafeEqual(expected, Buffer.from(code, 'hex')),
    );
}

export async function webhook(app, request) {
    const body = await rawBody(request);

    if (body === null) {
        // The rest is never read, so the connection can't be used again.
        return { status: 413, headers: { Connection: 'close' } };
    }

    const signature = request.headers['x-starsystem-signature'];

    if (!genuine(body, signature, app.webhookSecret, app.now())) {
        return { status: 401 };
    }

    app.api.forgetAll();

    return { status: 204 };
}
