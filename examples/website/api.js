// Everything this website asks StarSystem, and the answers it keeps.

const KEEP_FOR = 60_000;

// Anyone can ask for addresses that don't exist, so the map has a limit.
const MOST_KEPT = 500;

export class Unavailable extends Error {
    constructor(message, status) {
        super(message);
        this.status = status;
    }
}

export function contentApi(starsystem, now) {
    const kept = new Map();

    // The answer's body, or null when its status is one of `nothing`.
    async function request(path, { nothing = [404], ...options } = {}) {
        try {
            const response = await fetch(`${starsystem}/api/v1/${path}`, {
                ...options,
                // A redirect would take a preview token to another address.
                redirect: 'error',
                signal: AbortSignal.timeout(5000),
            });

            if (response.ok) {
                return await response.json();
            }

            const { code } = await response.json().catch(() => ({}));

            if (nothing.includes(response.status)) {
                return null;
            }

            throw new Unavailable(
                `StarSystem answered ${response.status} ${code ?? ''}`,
                response.status,
            );
        } catch (error) {
            if (error instanceof Unavailable) {
                throw error;
            }

            const cause = error.cause?.code ?? error.cause?.message;

            throw new Unavailable(
                `StarSystem could not be asked: ${cause ?? error.message}`,
            );
        }
    }

    const address = (path, query) =>
        query ? `${path}?${new URLSearchParams(query)}` : path;

    return {
        // For visitors. The promise is kept, so two visitors at once ask once.
        read(path, query) {
            const key = address(path, query);
            const held = kept.get(key);

            if (held && now() - held.at < KEEP_FOR) {
                return held.answer;
            }

            if (kept.size >= MOST_KEPT) {
                kept.clear();
            }

            const entry = { at: now() };

            entry.answer = request(key).catch((error) => {
                // A failure isn't kept, so the next visitor asks again.
                if (kept.get(key) === entry) {
                    kept.delete(key);
                }

                throw error;
            });
            kept.set(key, entry);

            return entry.answer;
        },

        // Past the cache, for a preview.
        ask: (path, query) => request(address(path, query)),

        forgetAll: () => kept.clear(),

        async tradeCode(code) {
            const answer = await request('preview', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ preview_code: code }),
                nothing: [401, 404],
            });

            return answer?.data ?? null;
        },

        async readPreview(model, id, token) {
            const answer = await request(
                `entries/${encodeURIComponent(model)}/${encodeURIComponent(id)}`,
                {
                    headers: { 'X-StarSystem-Preview': token },
                    nothing: [401, 404],
                },
            );

            return answer?.data ?? null;
        },
    };
}
