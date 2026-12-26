// A small server that answers as the content API does, from a table the test
// can change, and the website started against it.

import { once } from 'node:events';
import { createServer } from 'node:http';

import { start } from '../server.js';

export function entry(id, fields, published = true) {
    const day = String(id % 28 || 28).padStart(2, '0');

    return {
        id,
        published,
        created_at: `2026-12-${day}T10:00:00Z`,
        updated_at: null,
        trashed_at: null,
        version: 1,
        fields,
    };
}

export function file(name, more = {}) {
    return {
        id: '0b9f6f0e-2c1d-4a55-9a41-8c5b7f0e2d11',
        name,
        url: `http://localhost:8000/files/0b9f6f0e/${name}`,
        mime: 'image/png',
        size: 1200,
        width: 800,
        height: 600,
        alt: 'Bread in an oven',
        ...more,
    };
}

function listed(all, query) {
    const address = query.get('filter[address]')?.toLowerCase();
    let found = all.filter((one) => one.published);

    if (address !== undefined) {
        found = found.filter(
            (one) => one.fields.address.toLowerCase() === address,
        );
    }

    if (query.get('filter[in_menu]') === 'true') {
        found = found.filter((one) => one.fields.in_menu);
    }

    const newest = query.get('sort') === 'created_at' ? -1 : 1;
    found = found.toSorted((a, b) => newest * (b.id - a.id));

    const from = Number(query.get('cursor') ?? 0);
    const to = from + Number(query.get('limit') ?? 25);

    return {
        data: found.slice(from, to),
        next_cursor: to < found.length ? String(to) : null,
    };
}

function only(one, fields) {
    if (!fields) {
        return one;
    }

    const names = fields.split(',');
    const kept = Object.entries(one.fields).filter(([name]) =>
        names.includes(name),
    );

    return { ...one, fields: Object.fromEntries(kept) };
}

async function contentApi(table) {
    const requests = [];
    const tokens = new Map();

    const server = createServer(async (request, response) => {
        const url = new URL(request.url, 'http://stand-in');
        const [, , , kind, model, id] = url.pathname.split('/');
        const header = request.headers['x-starsystem-preview'];
        requests.push(`${request.method} ${decodeURIComponent(request.url)}`);

        const send = (status, body) => {
            response.writeHead(status, { 'Content-Type': 'application/json' });
            response.end(JSON.stringify(body));
        };
        const refuse = (status, code) =>
            send(status, { code, message: code, pointer: null, details: {} });

        if (table.menuDown && url.searchParams.has('filter[in_menu]')) {
            return refuse(400, 'filter_not_ready');
        }

        if (table.down) {
            return refuse(500, 'server_error');
        }

        if (kind === 'preview' && request.method === 'POST') {
            let body = '';

            for await (const chunk of request) {
                body += chunk;
            }

            const code = JSON.parse(body).preview_code;
            const pass = table.codes?.[code];

            if (!pass) {
                return refuse(401, 'preview_ended');
            }

            delete table.codes[code];

            const token = `spt_${tokens.size + 1}.signature`;
            tokens.set(token, pass);

            return send(200, {
                data: {
                    token,
                    expires_at: new Date(table.expires).toISOString(),
                    ...pass,
                },
            });
        }

        const all = table[model];

        if (kind !== 'entries' || !all) {
            return refuse(404, 'model_not_found');
        }

        if (id === undefined) {
            if (url.searchParams.get('cursor') === 'bad') {
                return refuse(400, 'invalid_cursor');
            }

            const list = listed(all, url.searchParams);
            const fields = url.searchParams.get('fields');

            return send(200, {
                ...list,
                data: list.data.map((one) => only({ ...one, model }, fields)),
            });
        }

        const pass = tokens.get(header);

        if (header !== undefined && !pass) {
            return refuse(401, 'preview_invalid');
        }

        const one = all.find((found) => found.id === Number(id));
        const seen =
            one &&
            (one.published || (pass?.model === model && pass.id === one.id));

        return seen
            ? send(200, { data: { ...one, model } })
            : refuse(404, 'entry_not_found');
    });

    server.listen(0);
    await once(server, 'listening');

    return {
        server,
        requests,
        url: `http://localhost:${server.address().port}`,
    };
}

export async function website(t, table = {}, settings = {}) {
    table.pages ??= [];
    table.news ??= [];

    const api = await contentApi(table);
    const clock = { time: Date.parse('2026-12-26T09:00:00Z') };
    table.expires ??= clock.time + 3_600_000;
    const logged = [];
    const server = start({
        starsystem: api.url,
        site: 'http://localhost:3000',
        port: 0,
        now: () => clock.time,
        log: (line) => logged.push(line),
        ...settings,
    });
    await once(server, 'listening');

    t.after(() => {
        for (const one of [server, api.server]) {
            one.closeAllConnections();
            one.close();
        }
    });

    const base = `http://localhost:${server.address().port}`;

    return {
        table,
        clock,
        logged,
        requests: api.requests,
        starsystem: api.url,
        async get(path, options = {}) {
            const response = await fetch(base + path, {
                redirect: 'manual',
                ...options,
            });

            return {
                status: response.status,
                headers: response.headers,
                body: await response.text(),
            };
        },
    };
}
