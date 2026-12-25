import { isSafeAddress } from '@/fields/editors/richText/extensions';

/**
 * The address a person typed as a link needs it, so "example.com" gets its
 * `https://` and an email address its `mailto:`. Null when it can't be one.
 */
export function linkAddress(typed: string): string | null {
    const address = typed.trim();

    if (address === '' || /\s/.test(address) || !isSafeAddress(address)) {
        return null;
    }

    if (/^(?:https?:|mailto:|tel:|[/#?.])/i.test(address)) {
        return address;
    }

    if (/^[^@/]+@[^@/]+\.[^@/]+$/.test(address)) {
        return `mailto:${address}`;
    }

    return /^[^/]+\.[^/.]{2,}/.test(address) ? `https://${address}` : null;
}
