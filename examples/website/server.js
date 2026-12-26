// Starts the website and maps each address to what answers it.

import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { pathToFileURL } from 'node:url';

import { contentApi, Unavailable } from './api.js';
import * as pages from './pages.js';
import * as preview from './preview.js';
import { webhook } from './webhook.js';

const STYLE = readFileSync(new URL('./style.css', import.meta.url), 'utf8');
const READ = ['GET', 'HEAD'];

const stylesheet = {
    status: 200,
    headers: {
        'Content-Type': 'text/css; charset=utf-8',
        'Cache-Control': 'public, max-age=3600',
    },
    body: STYLE,
};

// Null for a part that can't be decoded.
function decoded(part) {
    try {
        return decodeURIComponent(part);
    } catch {
        return null;
    }
}

// The methods an address takes and what answers it, or null when there is no
// such address. The fixed words are compared as they were sent.
function match(app, request, url) {
    const parts = url.pathname.slice(1).split('/');
    const [first, second, third] = parts;

    if (parts.length === 2 && first === 'news') {
        const address = decoded(second);

        return address ? [READ, () => pages.newsEntry(app, address)] : null;
    }

    // No HEAD under /preview, so a link checker can't use up a code.
    if (parts.length === 3 && first === 'preview') {
        const cookies = request.headers.cookie;

        return [['GET'], () => preview.show(app, second, third, cookies)];
    }

    if (parts.length !== 1) {
        return null;
    }

    switch (first) {
        case '':
            return [READ, () => pages.page(app, 'home')];
        case 'home':
            return [READ, () => ({ status: 301, headers: { Location: '/' } })];
        case 'news':
            return [
                READ,
                () => pages.newsList(app, url.searchParams.get('cursor')),
            ];
        case 'style.css':
            return [READ, () => stylesheet];
        case 'preview':
            return [
                ['GET'],
                () => preview.trade(app, url.searchParams.get('preview_code')),
            ];
        case 'webhook':
            return app.webhookSecret
                ? [['POST'], () => webhook(app, request)]
                : null;
        default: {
            const address = decoded(first);

            return address ? [READ, () => pages.page(app, address)] : null;
        }
    }
}

async function answer(app, request, url) {
    const found = match(app, request, url);

    if (!found) {
        return pages.notFound();
    }

    const [methods, run] = found;

    if (!methods.includes(request.method)) {
        return {
            ...pages.message(405, 'Not allowed', "This address can't do that."),
            headers: { Allow: methods.join(', ') },
        };
    }

    return run();
}

function failed(app, request, path, error) {
    const unavailable = error instanceof Unavailable;

    // The path without its query, which can hold a preview code.
    app.log(
        `${request.method} ${path} failed. ${unavailable ? error.message : error.stack}`,
    );

    return unavailable
        ? {
              ...pages.message(
                  503,
                  'Not available right now',
                  'This website could not get its content. Try again in a minute.',
              ),
              headers: { 'Retry-After': '60' },
          }
        : pages.message(500, 'Something went wrong', 'Try again in a minute.');
}

async function respond(app, request, response) {
    // Added to a host, so that "//name" stays a path and isn't read as one.
    const url = URL.parse(`http://website${request.url}`);
    const path = url?.pathname ?? '';

    let result;

    try {
        result = url ? await answer(app, request, url) : pages.notFound();
    } catch (error) {
        result = failed(app, request, path, error);
    }

    const { status, headers = {}, body = '' } = result;
    const kept =
        status >= 400 || request.method === 'POST'
            ? 'no-store'
            : 'public, max-age=60';

    response.writeHead(status, {
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': kept,
        'Content-Security-Policy': `default-src 'none'; style-src 'self'; img-src 'self' https: ${new URL(app.starsystem).origin}; base-uri 'none'; form-action 'none'; frame-ancestors 'none'`,
        'X-Content-Type-Options': 'nosniff',
        'Referrer-Policy': 'no-referrer',
        ...headers,
        // A preview is kept by nothing and listed nowhere, its errors too.
        ...(/^\/preview(\/|$)/.test(path) && {
            'Cache-Control': 'private, no-store',
            'X-Robots-Tag': 'noindex',
        }),
    });
    response.end(body);
}

export function start({
    starsystem,
    site,
    port,
    webhookSecret = '',
    now = Date.now,
    log = console.error,
}) {
    const api = contentApi(starsystem, now);
    const app = { starsystem, site, webhookSecret, now, log, api };

    return createServer((request, response) =>
        respond(app, request, response),
    ).listen(port);
}

function settings(env) {
    const starsystem = env.STARSYSTEM_URL || 'http://localhost:8000';

    if (!/^https?:$/.test(URL.parse(starsystem)?.protocol)) {
        console.error(
            'STARSYSTEM_URL has to be an address such as https://cms.example.com.',
        );
        process.exit(1);
    }

    return {
        starsystem: new URL(starsystem).href.replace(/\/+$/, ''),
        site: env.SITE_URL || 'http://localhost:3000',
        port: Number(env.PORT || 3000),
        webhookSecret: env.WEBHOOK_SECRET ?? '',
    };
}

// Run by hand. The tests import start() instead.
if (import.meta.url === pathToFileURL(process.argv[1]).href) {
    const own = settings(process.env);

    start(own).on('listening', () => console.log(`Open ${own.site}`));
}
