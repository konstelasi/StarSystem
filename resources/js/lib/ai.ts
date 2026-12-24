import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { xsrfToken } from '@/lib/files';

/**
 * A request for AI help that gave nothing, with a message the person can
 * read as is. `detail` is the provider's own explanation, which only the
 * settings page gets.
 */
export class AiError extends Error {
    constructor(
        message: string,
        public readonly detail: string | null = null,
    ) {
        super(message);
        this.name = 'AiError';
    }
}

/** Whether this site has a provider connected and the account may use it. */
export function useAiHelp() {
    const page = usePage();

    return computed(() => page.props.aiHelp === true);
}

function messageFor(status: number, message: unknown): string {
    switch (true) {
        case status === 419 || status === 401:
            return 'Your session expired. Reload the page and try again.';
        case status === 423:
            return 'Confirm your password again. Reload the page to do so.';
        case status === 403:
            return "Your role doesn't allow this.";
        case status === 429:
            return "That's a lot of requests in a short time. Wait a minute and try again.";
        case status === 422 && typeof message === 'string' && message !== '':
            return message as string;
        case status === 504 || status === 524:
            return 'The server gave up waiting for the answer. Try again, or ask for something shorter.';
        default:
            return 'Something went wrong on the server. Try again in a moment.';
    }
}

/** Sends one request for AI help. Nothing it does is saved. */
export async function askAi<T>(
    url: string,
    body: Record<string, unknown> = {},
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
        throw new AiError(
            'The connection dropped before an answer came. Try again.',
        );
    }

    const answer = (await response.json().catch(() => null)) as
        | (T & { message?: unknown; detail?: unknown })
        | null;

    if (!response.ok || answer === null) {
        throw new AiError(
            messageFor(response.status, answer?.message),
            typeof answer?.detail === 'string' ? answer.detail : null,
        );
    }

    return answer;
}
