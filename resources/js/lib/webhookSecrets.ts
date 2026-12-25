export type NewSecret = { id: number; name: string; secret: string };

/**
 * Adds a secret that just arrived to those not closed yet. It comes with a
 * name only, and names can repeat, so it belongs to the newest of that name.
 */
export function withSecret(
    shown: NewSecret[],
    sent: { name: string; secret: string },
    webhooks: { id: number; name: string }[],
): NewSecret[] {
    const id = Math.max(
        0,
        ...webhooks
            .filter((webhook) => webhook.name === sent.name)
            .map((webhook) => webhook.id),
    );

    return [
        ...shown.filter((other) => other.secret !== sent.secret),
        { id, ...sent },
    ];
}

export const withoutWebhook = (shown: NewSecret[], id: number): NewSecret[] =>
    shown.filter((other) => other.id !== id);
