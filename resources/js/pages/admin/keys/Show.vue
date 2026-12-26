<script setup lang="ts">
import { Head, Link, setLayoutProps, usePage } from '@inertiajs/vue3';
import { Copy, Pencil } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import KeyStatus from '@/components/keys/KeyStatus.vue';
import RevokeKeyDialog from '@/components/keys/RevokeKeyDialog.vue';
import RotateKeyDialog from '@/components/keys/RotateKeyDialog.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useAbilities } from '@/composables/useAbilities';
import { relativeTime } from '@/lib/time';
import { show as guide } from '@/routes/admin/guides';
import { edit, index, show } from '@/routes/admin/keys';
import { edit as entry } from '@/routes/admin/models/entries';
import type { ApiKeyRow, KeySave } from '@/types/keys';

const props = defineProps<{
    apiKey: ApiKeyRow;
    permissions: { model: string; may: string[] }[];
    files: string[];
    /** What its tools of modules come to. */
    tools: string[];
    /** What AI apps saved with it lately, newest first. */
    saves: KeySave[];
    /** Whether this person holds everything the key does. */
    changeable: boolean;
    /** Where the API of this site answers. */
    apiUrl: string;
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'API keys', href: index() },
        { title: props.apiKey.name, href: show(props.apiKey.id) },
    ],
});

const { can } = useAbilities();

// Sent once, after the key was made or got a new secret. It is never a page
// prop, so neither a reload nor the browser's history brings it back.
const secret = ref<string | null>(null);
const page = usePage();
watch(
    () => page.flash,
    (flash) => {
        const sent = (flash as { secret?: string } | undefined)?.secret;

        if (sent) {
            secret.value = sent;
        }
    },
    { immediate: true },
);

// Put together here, so the secret is never part of a page prop.
const command = computed(
    () =>
        `curl ${props.apiUrl}/models -H "Authorization: Bearer ${secret.value}"`,
);

async function copy(text: string, what: 'secret' | 'command') {
    try {
        await navigator.clipboard.writeText(text);
        toast.success(`The ${what} is copied.`);
    } catch {
        toast.error(
            `Your browser blocked copying. Select the ${what} instead.`,
        );
    }
}

const did: Record<string, string> = {
    create_entry: 'Created',
    update_entry: 'Changed',
    set_published: 'Published or unpublished',
    propose_change: 'Suggested a change to',
    trash_entry: 'Moved to the trash',
    add_file_from_address: 'Added a file from a web address',
    update_file: 'Set the alt text of a file',
};

const full = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString() : undefined;
</script>

<template>
    <Head :title="apiKey.name" />

    <PageBody>
        <PageHeader :title="apiKey.name">
            <template #badge>
                <KeyStatus :status="apiKey.status" />
            </template>
            <template v-if="apiKey.status !== 'revoked'" #actions>
                <Button
                    v-if="changeable && can('keys.update')"
                    variant="secondary"
                    as-child
                >
                    <Link :href="edit(apiKey.id)">
                        <Pencil />
                        Edit
                    </Link>
                </Button>
                <RotateKeyDialog
                    v-if="changeable && can('keys.update')"
                    :api-key="apiKey"
                    :overlapping="apiKey.old !== null"
                />
                <RevokeKeyDialog v-if="can('keys.revoke')" :api-key="apiKey" />
            </template>
        </PageHeader>

        <section
            v-if="secret"
            class="grid gap-3 rounded-lg border-2 border-primary p-4"
            data-test="key-secret"
        >
            <h2 class="text-base">Copy the secret now</h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                It won't be shown again. If you lose it, make a new one here.
                Whoever has it can do everything this key may do, so keep it out
                of web pages, public code and chats.
            </p>
            <div class="flex max-w-3xl items-center gap-2">
                <Input
                    :model-value="secret"
                    readonly
                    class="font-mono"
                    aria-label="Secret"
                    @focus="($event.target as HTMLInputElement).select()"
                />
                <Button type="button" @click="copy(secret, 'secret')">
                    <Copy />
                    Copy
                </Button>
            </div>
            <p class="text-sm text-muted-foreground">
                The app sends it with each request in the header
                <code class="font-mono text-foreground"
                    >Authorization: Bearer ssk_…</code
                >
            </p>

            <div class="grid max-w-3xl gap-2 border-t pt-3">
                <h3 class="text-sm font-medium">Try it</h3>
                <p class="text-sm text-muted-foreground">
                    The API is at
                    <code class="font-mono break-all text-foreground"
                        >{{ apiUrl }}/</code
                    >. This command lists the models the key can reach.
                </p>
                <div class="flex items-start gap-2">
                    <code
                        class="min-w-0 flex-1 rounded-md bg-muted p-3 font-mono text-xs break-all"
                        >{{ command }}</code
                    >
                    <Button
                        type="button"
                        variant="secondary"
                        @click="copy(command, 'command')"
                    >
                        <Copy />
                        Copy
                    </Button>
                </div>
                <Link
                    :href="guide('content-api')"
                    class="justify-self-start text-sm underline underline-offset-4"
                >
                    Read the API guide
                </Link>
            </div>
        </section>

        <p
            v-if="
                apiKey.maker && apiKey.makerLeft && apiKey.status !== 'revoked'
            "
            class="max-w-prose rounded-lg border border-destructive/40 px-4 py-3 text-sm"
        >
            {{ apiKey.maker }} made this key and can no longer use this site.
            The key still works, and they may have kept the secret. Make a new
            secret, or revoke the key if nothing uses it.
        </p>

        <div class="grid items-start gap-8 lg:grid-cols-[minmax(0,1fr)_19rem]">
            <section class="grid gap-5">
                <h2 class="text-base">What it may do</h2>
                <div v-for="row in permissions" :key="row.model">
                    <h3 class="text-sm font-medium">{{ row.model }}</h3>
                    <ul class="mt-1 text-sm text-muted-foreground">
                        <li v-for="line in row.may" :key="line">{{ line }}</li>
                    </ul>
                </div>
                <div v-if="files.length > 0">
                    <h3 class="text-sm font-medium">Media</h3>
                    <ul class="mt-1 text-sm text-muted-foreground">
                        <li v-for="line in files" :key="line">{{ line }}</li>
                    </ul>
                </div>
                <div v-if="tools.length > 0">
                    <h3 class="text-sm font-medium">Tools from modules</h3>
                    <ul class="mt-1 text-sm text-muted-foreground">
                        <li v-for="line in tools" :key="line">{{ line }}</li>
                    </ul>
                </div>
                <p
                    v-if="
                        permissions.length === 0 &&
                        files.length === 0 &&
                        tools.length === 0
                    "
                    class="text-sm text-muted-foreground"
                >
                    Nothing. The models it was made for have been deleted.
                </p>
                <p
                    v-if="!changeable && apiKey.status !== 'revoked'"
                    class="max-w-prose text-sm text-muted-foreground"
                >
                    This key may do more than you may, so you can't change it or
                    give it a new secret.
                </p>
            </section>

            <dl class="divide-y rounded-lg border text-sm">
                <div class="px-4 py-3">
                    <dt class="text-muted-foreground">Secret</dt>
                    <dd>
                        Ends in
                        <span class="font-mono">{{ apiKey.endsIn }}</span>
                    </dd>
                    <dd v-if="apiKey.old" class="mt-1">
                        The old one, ending in
                        <span class="font-mono">{{ apiKey.old.endsIn }}</span
                        >, works until {{ full(apiKey.old.until) }}
                    </dd>
                </div>
                <div class="px-4 py-3">
                    <dt class="text-muted-foreground">Last used</dt>
                    <dd :title="full(apiKey.lastUsedAt)">
                        {{
                            apiKey.lastUsedAt
                                ? relativeTime(apiKey.lastUsedAt)
                                : 'Never used'
                        }}
                    </dd>
                </div>
                <div v-if="apiKey.revokedAt" class="px-4 py-3">
                    <dt class="text-muted-foreground">Revoked</dt>
                    <dd>{{ full(apiKey.revokedAt) }}</dd>
                </div>
                <div v-else class="px-4 py-3">
                    <dt class="text-muted-foreground">Expires</dt>
                    <dd>{{ full(apiKey.expiresAt) ?? 'Never' }}</dd>
                </div>
                <div class="px-4 py-3">
                    <dt class="text-muted-foreground">Made</dt>
                    <dd>
                        {{ full(apiKey.createdAt) }} by
                        {{ apiKey.maker ?? 'someone whose account is gone' }}
                    </dd>
                    <dd class="mt-1">
                        {{
                            apiKey.connectedFrom
                                ? `Connected by signing in from ${apiKey.connectedFrom}`
                                : 'The secret was copied by hand'
                        }}
                    </dd>
                </div>
            </dl>
        </div>

        <section v-if="saves.length > 0" class="grid max-w-3xl gap-3">
            <h2 class="text-base">Saved by AI apps</h2>
            <ul class="divide-y border-y text-sm" data-test="key-saves">
                <li
                    v-for="(save, n) in saves"
                    :key="n"
                    class="flex flex-wrap justify-between gap-x-6 gap-y-1 py-2"
                >
                    <span>
                        {{ save.label ?? did[save.tool] ?? save.tool }}
                        <Link
                            v-if="save.model && save.entry"
                            :href="
                                entry({
                                    model: save.model.id,
                                    entry: save.entry,
                                })
                            "
                            class="underline underline-offset-4"
                            >{{ save.model.label }} {{ save.entry }}</Link
                        >
                    </span>
                    <span
                        class="text-muted-foreground"
                        :title="full(save.at)"
                        >{{ relativeTime(save.at) }}</span
                    >
                </li>
            </ul>
            <p class="text-sm text-muted-foreground">
                The last 50, kept for three months. What an app only read isn't
                listed.
            </p>
        </section>
    </PageBody>
</template>
