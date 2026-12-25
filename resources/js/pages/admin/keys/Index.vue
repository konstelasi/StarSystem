<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronRight, PlusCircle } from '@lucide/vue';
import KeyStatus from '@/components/keys/KeyStatus.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { useAbilities } from '@/composables/useAbilities';
import { relativeTime } from '@/lib/time';
import { show as guide } from '@/routes/admin/guides';
import { create, index, show } from '@/routes/admin/keys';
import type { ApiKeyRow } from '@/types/keys';

defineProps<{
    keys: ApiKeyRow[];
    revoked: ApiKeyRow[];
    /** Where the API of this site answers. */
    apiUrl: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'API keys', href: index() }],
    },
});

const { can } = useAbilities();

const full = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString() : undefined;

const day = (iso: string) =>
    new Date(iso).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });
</script>

<template>
    <Head title="API keys" />

    <PageBody>
        <PageHeader
            title="API keys"
            description="A key lets an app or an AI assistant read and write this site's content without a person's password. Make one for each app, so you can stop one without touching the others."
        >
            <template v-if="can('keys.create')" #actions>
                <Button as-child>
                    <Link :href="create()">
                        <PlusCircle />
                        New key
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <p class="text-sm text-muted-foreground">
            The API of this site is at
            <code class="font-mono break-all text-foreground"
                >{{ apiUrl }}/</code
            >.
            <Link
                :href="guide('content-api')"
                class="text-foreground underline underline-offset-4"
            >
                Read the API guide
            </Link>
        </p>

        <p
            v-if="keys.length === 0"
            class="max-w-prose rounded-lg border px-4 py-3 text-sm text-muted-foreground"
        >
            No app has a key to this site. Anyone can still read what you have
            made public, without a key.
        </p>

        <div v-else class="data-table rounded-lg border">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="px-4 py-2">Key</th>
                        <th class="px-4 py-2">State</th>
                        <th class="px-4 py-2 max-sm:hidden">Last used</th>
                        <th class="px-4 py-2 max-md:hidden">Expires</th>
                        <th class="px-4 py-2 max-md:hidden">Made by</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="key in keys"
                        :key="key.id"
                        class="align-top"
                        :data-test="`key-${key.id}`"
                    >
                        <td class="px-4 py-2">
                            <Link
                                :href="show(key.id)"
                                class="font-medium underline-offset-4 hover:underline"
                                >{{ key.name }}</Link
                            >
                            <div class="text-xs text-muted-foreground">
                                ends in
                                <span class="font-mono">{{ key.endsIn }}</span>
                            </div>
                            <div
                                v-if="key.old"
                                class="text-xs text-muted-foreground"
                            >
                                The old secret, ending in
                                <span class="font-mono">{{
                                    key.old.endsIn
                                }}</span
                                >, works until {{ full(key.old.until) }}
                            </div>
                        </td>
                        <td class="px-4 py-2">
                            <KeyStatus :status="key.status" />
                        </td>
                        <td
                            class="px-4 py-2 max-sm:hidden"
                            :title="full(key.lastUsedAt)"
                        >
                            {{
                                key.lastUsedAt
                                    ? relativeTime(key.lastUsedAt)
                                    : 'Never used'
                            }}
                        </td>
                        <td class="px-4 py-2 max-md:hidden">
                            {{ key.expiresAt ? day(key.expiresAt) : 'Never' }}
                        </td>
                        <td class="px-4 py-2 max-md:hidden">
                            {{ key.maker ?? 'Someone whose account is gone' }}
                            <div
                                v-if="key.maker && key.makerLeft"
                                class="text-xs text-destructive"
                            >
                                Can no longer use this site
                            </div>
                            <div
                                v-else
                                class="text-xs text-muted-foreground"
                                :title="full(key.createdAt)"
                            >
                                {{
                                    key.createdAt
                                        ? relativeTime(key.createdAt)
                                        : ''
                                }}
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Collapsible v-if="revoked.length > 0">
            <CollapsibleTrigger
                class="group flex items-center gap-2 text-sm text-muted-foreground"
            >
                <ChevronRight
                    class="size-4 transition-transform group-data-[state=open]:rotate-90"
                />
                {{ revoked.length }} revoked
            </CollapsibleTrigger>
            <CollapsibleContent>
                <ul class="mt-2 grid gap-1 pl-6 text-sm">
                    <li v-for="key in revoked" :key="key.id">
                        <Link
                            :href="show(key.id)"
                            class="underline-offset-4 hover:underline"
                            >{{ key.name }}</Link
                        >
                        <span class="text-muted-foreground">
                            stopped
                            {{ key.revokedAt ? day(key.revokedAt) : '' }}
                        </span>
                    </li>
                </ul>
            </CollapsibleContent>
        </Collapsible>
    </PageBody>
</template>
