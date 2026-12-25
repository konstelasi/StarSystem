<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import DisconnectDialog from '@/components/ai-apps/DisconnectDialog.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useAbilities } from '@/composables/useAbilities';
import { checkAddress } from '@/lib/aiAppsCheck';
import { relativeTime } from '@/lib/time';
import { index, update } from '@/routes/admin/ai-apps';
import { show as guide } from '@/routes/admin/guides';
import { create, show } from '@/routes/admin/keys';

type ConnectedApp = {
    id: number;
    name: string;
    host: string;
    person: string | null;
    connectedAt: string | null;
    lastUsedAt: string | null;
    expiresAt: string | null;
    expired: boolean;
    may: string[];
};

const props = defineProps<{
    on: boolean;
    address: string;
    /** Whether the site was opened in a way that keeps a secret safe on its way. */
    encrypted: boolean;
    maySwitchOn: boolean;
    maySwitchOff: boolean;
    mayDisconnect: boolean;
    apps: ConnectedApp[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'AI apps', href: index() }],
    },
});

const { can } = useAbilities();

const switching = ref(false);

function toggle(on: boolean) {
    router.put(
        update().url,
        { on },
        {
            preserveScroll: true,
            onStart: () => (switching.value = true),
            onFinish: () => (switching.value = false),
        },
    );
}

const checked = ref<'no' | 'trying' | 'fine' | 'wrong'>('no');
const problem = ref<string | null>(null);

async function check() {
    checked.value = 'trying';
    problem.value = await checkAddress(props.address, props.encrypted);
    checked.value = problem.value === null ? 'fine' : 'wrong';
}

onMounted(() => props.on && check());
watch(
    () => props.on,
    (on) => (on ? check() : (checked.value = 'no')),
);

async function copy() {
    try {
        await navigator.clipboard.writeText(props.address);
        toast.success('Address copied.');
    } catch {
        toast.error(
            'Your browser blocked copying. Select the address instead.',
        );
    }
}

const day = (iso: string) =>
    new Date(iso).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });

const full = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString() : undefined;
</script>

<template>
    <Head title="AI apps" />

    <PageBody>
        <PageHeader
            title="AI apps"
            description="Work on this site's content from an app such as Claude or ChatGPT. You ask there, and the app finds, writes and changes entries here, within what you allowed it."
        />

        <p class="text-sm">
            <Link :href="guide('ai-apps')" class="underline underline-offset-4">
                Read the guide
            </Link>
        </p>

        <div
            class="flex max-w-3xl items-start justify-between gap-6 rounded-lg border p-4"
        >
            <div class="grid gap-1">
                <Label for="ai-apps-on">Let AI apps connect</Label>
                <p class="text-sm text-muted-foreground">
                    <template v-if="on">
                        Each app still needs someone here to sign in and say
                        what it may do. Switching this off stops every app at
                        once and forgets none of them.
                    </template>
                    <template v-else>
                        No app can reach the content this way.
                        {{
                            apps.length > 0
                                ? 'The apps below come back when you switch this on.'
                                : ''
                        }}
                    </template>
                </p>
            </div>
            <Switch
                id="ai-apps-on"
                :model-value="on"
                :disabled="switching || (on ? !maySwitchOff : !maySwitchOn)"
                @update:model-value="(next) => toggle(next === true)"
            />
        </div>

        <section v-if="on" class="grid max-w-3xl gap-5">
            <div class="grid gap-2">
                <Label for="ai-apps-address">Address to give the app</Label>
                <div class="flex items-center gap-2">
                    <Input
                        id="ai-apps-address"
                        :model-value="address"
                        readonly
                        class="font-mono"
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                    <Button type="button" @click="copy">
                        <Copy />
                        Copy
                    </Button>
                </div>
                <div class="text-sm" aria-live="polite">
                    <p
                        v-if="checked === 'trying'"
                        class="text-muted-foreground"
                    >
                        Trying the address from your browser.
                    </p>
                    <p
                        v-else-if="checked === 'fine'"
                        class="flex items-center gap-1.5 text-muted-foreground"
                    >
                        <Check class="size-4" />
                        It answers your browser as it should. An app comes from
                        the internet, so the site has to be reachable from there
                        too.
                    </p>
                    <p v-else-if="checked === 'wrong'" class="text-destructive">
                        {{ problem }}
                        <button
                            type="button"
                            class="underline underline-offset-4"
                            @click="check"
                        >
                            Try again
                        </button>
                    </p>
                </div>
            </div>

            <Tabs default-value="claude">
                <TabsList>
                    <TabsTrigger value="claude">Claude</TabsTrigger>
                    <TabsTrigger value="chatgpt">ChatGPT</TabsTrigger>
                    <TabsTrigger value="other">Another app</TabsTrigger>
                </TabsList>
                <TabsContent value="claude" class="pt-3 text-sm">
                    <ol class="grid list-decimal gap-1.5 pl-5">
                        <li>
                            In Claude, open
                            <a
                                href="https://claude.ai/customize/connectors"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="underline underline-offset-4"
                                >Connectors</a
                            >, then choose Add and Add custom connector.
                        </li>
                        <li>
                            Paste the address and keep the sign-in settings that
                            Claude finds by itself.
                        </li>
                        <li>
                            Choose Connect. Your browser comes back to this site
                            and asks what Claude may do.
                        </li>
                    </ol>
                    <p class="mt-3 text-muted-foreground">
                        With a Team or Enterprise plan, an owner of the
                        organization adds the address first.
                    </p>
                </TabsContent>
                <TabsContent value="chatgpt" class="pt-3 text-sm">
                    <ol class="grid list-decimal gap-1.5 pl-5">
                        <li>
                            In ChatGPT on the web, open
                            <a
                                href="https://chatgpt.com/plugins"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="underline underline-offset-4"
                                >Plugins</a
                            >, then choose the plus button and Add custom MCP
                            server.
                        </li>
                        <li>
                            Give it a name, paste the address as the Server URL
                            and choose OAuth.
                        </li>
                        <li>
                            Create the plugin and install it. Your browser comes
                            back to this site and asks what ChatGPT may do.
                        </li>
                        <li>
                            In a chat, type @ and pick it by the name you gave.
                        </li>
                    </ol>
                </TabsContent>
                <TabsContent value="other" class="pt-3 text-sm">
                    <p class="max-w-prose">
                        Any app that speaks the Model Context Protocol can use
                        the address. If it can't sign in, give it a key in the
                        header
                        <code class="font-mono"
                            >Authorization: Bearer ssk_…</code
                        >.
                        <Link
                            v-if="can('keys.create')"
                            :href="create()"
                            class="underline underline-offset-4"
                            >Make a key</Link
                        >
                    </p>
                </TabsContent>
            </Tabs>
        </section>

        <section v-if="apps.length > 0" class="grid gap-3">
            <h2 class="text-base">Connected apps</h2>
            <div class="data-table rounded-lg border">
                <table class="w-full text-sm">
                    <thead>
                        <tr>
                            <th class="px-4 py-2">App</th>
                            <th class="px-4 py-2 max-lg:hidden">
                                What it may do
                            </th>
                            <th class="px-4 py-2 max-sm:hidden">Last used</th>
                            <th class="px-4 py-2 max-md:hidden">
                                Connected until
                            </th>
                            <th v-if="mayDisconnect" class="px-4 py-2">
                                <span class="sr-only">Disconnect</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="app in apps"
                            :key="app.id"
                            class="align-top"
                            :data-test="`ai-app-${app.id}`"
                        >
                            <td class="px-4 py-2">
                                <Link
                                    :href="show(app.id)"
                                    class="font-medium underline-offset-4 hover:underline"
                                    >{{ app.name }}</Link
                                >
                                <div class="text-xs text-muted-foreground">
                                    {{ app.host }}, connected by
                                    {{
                                        app.person ??
                                        'someone whose account is gone'
                                    }}
                                    <template v-if="app.connectedAt">
                                        on {{ day(app.connectedAt) }}
                                    </template>
                                </div>
                            </td>
                            <td
                                class="px-4 py-2 text-muted-foreground max-lg:hidden"
                            >
                                <ul>
                                    <li v-for="line in app.may" :key="line">
                                        {{ line }}
                                    </li>
                                </ul>
                            </td>
                            <td
                                class="px-4 py-2 max-sm:hidden"
                                :title="full(app.lastUsedAt)"
                            >
                                {{
                                    app.lastUsedAt
                                        ? relativeTime(app.lastUsedAt)
                                        : 'Never used'
                                }}
                            </td>
                            <td class="px-4 py-2 max-md:hidden">
                                <span
                                    v-if="app.expired"
                                    class="text-destructive"
                                    >Ended. Connect it again from the app.</span
                                >
                                <template v-else>{{
                                    app.expiresAt
                                        ? day(app.expiresAt)
                                        : 'No end'
                                }}</template>
                            </td>
                            <td
                                v-if="mayDisconnect"
                                class="px-2 py-1 text-right"
                            >
                                <DisconnectDialog :app="app" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
        <p v-else-if="on" class="text-sm text-muted-foreground">
            No app is connected yet.
        </p>
    </PageBody>
</template>
