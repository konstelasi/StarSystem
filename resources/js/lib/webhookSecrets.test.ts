import { describe, expect, test } from 'vite-plus/test';
import { withSecret, withoutWebhook } from '@/lib/webhookSecrets';

const webhooks = [
    { id: 3, name: 'Build' },
    { id: 7, name: 'Build' },
    { id: 5, name: 'Mail' },
];

describe('withSecret', () => {
    test('keeps the secrets that were not closed yet', () => {
        const first = withSecret([], { name: 'Mail', secret: 'one' }, webhooks);

        expect(
            withSecret(first, { name: 'Build', secret: 'two' }, webhooks),
        ).toEqual([
            { id: 5, name: 'Mail', secret: 'one' },
            { id: 7, name: 'Build', secret: 'two' },
        ]);
    });

    test('lists a secret once however often it arrives', () => {
        const sent = { name: 'Mail', secret: 'one' };

        expect(
            withSecret(withSecret([], sent, webhooks), sent, webhooks),
        ).toHaveLength(1);
    });
});

describe('withoutWebhook', () => {
    test('drops the secret of the deleted webhook and no other of its name', () => {
        const shown = [
            { id: 3, name: 'Build', secret: 'old' },
            { id: 7, name: 'Build', secret: 'new' },
        ];

        expect(withoutWebhook(shown, 3)).toEqual([shown[1]]);
    });
});
