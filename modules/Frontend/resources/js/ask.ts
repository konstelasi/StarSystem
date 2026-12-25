/** A request that gave nothing, with a sentence the person can read as it is. */
export class AskError extends Error {}

/** The same wording core uses for its own requests for AI help. */
function messageFor(status: number, message: unknown): string {
    switch (true) {
        case status === 419 || status === 401:
            return 'Your session expired. Reload the page and try again.';
        case status === 403:
            return "Your role doesn't allow this.";
        case status === 404:
            return 'This is no longer offered here. Reload the page.';
        case status === 429:
            return "That's a lot of requests in a short time. Wait a minute and try again.";
        case status === 422 && typeof message === 'string' && message !== '':
            return message as string;
        case status === 504 || status === 524:
            return 'The server gave up waiting for the answer. Try again.';
        default:
            return 'Something went wrong on the server. Try again in a moment.';
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Posts JSON and gives the JSON answered, or throws an AskError. */
export async function ask<T>(
    url: string,
    body: Record<string, unknown>,
): Promise<T> {
    let response: Response;

    try {
        response = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(body),
            credentials: 'same-origin',
        });
    } catch {
        throw new AskError(
            'The connection dropped before an answer came. Try again.',
        );
    }

    const answer = (await response.json().catch(() => null)) as
        | (T & { message?: unknown })
        | null;

    if (!response.ok || answer === null) {
        throw new AskError(messageFor(response.status, answer?.message));
    }

    return answer;
}
