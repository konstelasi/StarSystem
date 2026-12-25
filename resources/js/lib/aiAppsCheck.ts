type Fetch = typeof fetch;

/**
 * Tries the address an AI app would use, from this browser, and says in words
 * what stands in the way. Null means that nothing does.
 *
 * The key it sends is made up. A site that got it says the key is not valid,
 * and a site that says there was no key never got the header.
 */
export async function checkAddress(
    address: string,
    encrypted: boolean,
    send: Fetch = fetch,
): Promise<string | null> {
    if (!encrypted) {
        return 'This site is open over http. AI apps only connect over https, so set up a certificate at your web host first.';
    }

    const { origin, pathname } = new URL(address);

    try {
        const document = await send(
            `${origin}/.well-known/oauth-protected-resource${pathname}`,
            { credentials: 'omit' },
        );
        const says = document.ok
            ? await document.json().catch(() => null)
            : null;

        if (says?.resource !== address) {
            return "Your web host answers addresses that start with /.well-known/ by itself, so an app can't find where to sign in. Ask the host to pass them on to the site. An app that takes a typed key still works.";
        }

        const answer = await send(address, {
            method: 'POST',
            credentials: 'omit',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json, text/event-stream',
                Authorization: 'Bearer ssk_address_check',
            },
            body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }),
        });
        const code = (await answer.json().catch(() => null))?.error?.data?.code;

        if (code === 'key_required') {
            return "Your web host removes the Authorization header, so an app can't prove who it is. Ask the host to pass that header on to PHP.";
        }

        // Too many tries is an answer of the site too, so the way is open.
        if (code !== 'key_invalid' && code !== 'rate_limited') {
            return `The address answered with ${answer.status} instead of asking for a key. Something between this browser and the site may be blocking it, such as a firewall of your web host.`;
        }
    } catch {
        return "This browser couldn't reach the address. Check that the site's domain and its certificate work.";
    }

    return null;
}
