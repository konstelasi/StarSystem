<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Copy } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAbilities } from '@/composables/useAbilities';
import { relativeTime } from '@/lib/time';
import { withoutWebhook, withSecret } from '@/lib/webhookSecrets';
import type { NewSecret } from '@/lib/webhookSecrets';
import { show as guide } from '@/routes/admin/guides';
import { destroy, index, store, test, update } from '@/routes/admin/webhooks';

type Webhook = {
    id: number;
    name: string;
    host: string;
    active: boolean;
    lastCalledAt: string | null;
    lastStatus: number | null;
    lastError: string | null;
    /** The last try of a call failed, and there won't be another. */
    givenUp: boolean;
    /** A call that has not got through yet. */
    waiting: { tries: number; nextAt: string } | null;
};

const props = defineProps<{
    webhooks: Webhook[];
    /** How many a site may have. */
    most: number;
    /** Whether a scheduled run works on this host, which retries need. */
    scheduled: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Webhooks', href: index() }],
    },
});

const { can } = useAbilities();

const form = useForm({ name: '', url: '' });

function add() {
    form.submit(store(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

const focusOn = async (id: string) => {
    await nextTick();
    document.getElementById(id)?.focus();
};

const focusHeading = () => {
    const heading = document.querySelector('h1');

    if (heading) {
        heading.tabIndex = -1;
        heading.focus();
    }
};

// Sent once, after adding. It is never a page prop, so neither a reload nor
// the browser's history brings it back. Each stays until it is closed.
const added = ref<NewSecret[]>([]);
const page = usePage();
watch(
    () => page.flash,
    (flash) => {
        const sent = (
            flash as
                | { webhookSecret?: { name: string; secret: string } }
                | undefined
        )?.webhookSecret;

        if (sent) {
            added.value = withSecret(added.value, sent, props.webhooks);
            void focusOn(`webhook-secret-${added.value.at(-1)?.id}`);
        }
    },
    // After the list on the page holds the new webhook.
    { immediate: true, flush: 'post' },
);

function close(id: number) {
    added.value = withoutWebhook(added.value, id);
    focusHeading();
}

async function copy(secret: string) {
    try {
        await navigator.clipboard.writeText(secret);
        toast.success('The secret is copied.');
    } catch {
        toast.error('Your browser blocked copying. Select the secret instead.');
    }
}

const busy = ref<number | null>(null);
const deleting = ref<number | null>(null);

// Without preserveState the page is built again and the secrets are gone.
const options = (webhook: Webhook) => ({
    preserveScroll: true,
    preserveState: true,
    onStart: () => (busy.value = webhook.id),
    onFinish: () => (busy.value = null),
});

// Each pair of buttons replaces the other, so the focus is handed over.
function ask(id: number) {
    deleting.value = id;
    void focusOn(`webhook-keep-${id}`);
}

function keep(id: number) {
    deleting.value = null;
    void focusOn(`webhook-delete-${id}`);
}

function sendTest(webhook: Webhook) {
    router.visit(test(webhook.id), options(webhook));
}

function toggle(webhook: Webhook) {
    router.visit(update(webhook.id), {
        ...options(webhook),
        data: { active: !webhook.active },
    });
}

function remove(webhook: Webhook) {
    router.visit(destroy(webhook.id), {
        ...options(webhook),
        onSuccess: () => close(webhook.id),
        onFinish: () => {
            busy.value = null;
            deleting.value = null;
        },
    });
}

const clock = (iso: string) =>
    new Date(iso).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });

function lastCall(webhook: Webhook): string {
    if (webhook.lastCalledAt === null) {
        return 'Not called yet.';
    }

    const when = relativeTime(webhook.lastCalledAt);

    return webhook.lastError === null
        ? `Last call ${when}, answered ${webhook.lastStatus}.`
        : `The last call failed ${when}. ${webhook.lastError}`;
}

/** What happens to a call that has not got through yet. */
function next(webhook: Webhook): string | null {
    if (!webhook.active) {
        return 'Switched off, so it is not called.';
    }

    if (webhook.givenUp) {
        return 'Given up after 6 tries. The next change starts anew.';
    }

    if (webhook.waiting === null) {
        return null;
    }

    if (webhook.waiting.tries === 0) {
        return props.scheduled
            ? 'A change is waiting to be sent.'
            : 'A change is waiting and goes out with the next one.';
    }

    return props.scheduled
        ? `It will be tried again at ${clock(webhook.waiting.nextAt)}.`
        : `It will be tried again with the next change after ${clock(webhook.waiting.nextAt)}.`;
}

const full = computed(() => props.webhooks.length >= props.most);
</script>

<template>
    <Head title="Webhooks" />

    <PageBody>
        <PageHeader
            title="Webhooks"
            description="When public content changes, StarSystem calls the addresses below, so a website that is built ahead of time can build itself again, or an automation can start."
        />

        <p class="max-w-prose text-sm text-muted-foreground">
            A call names what changed and holds none of the text. Changes to
            drafts are not told.
            <Link
                :href="guide('content-api')"
                class="text-foreground underline underline-offset-4"
            >
                How a service checks a call
            </Link>
        </p>

        <p
            v-if="!scheduled"
            class="max-w-prose rounded-lg border border-destructive/40 px-4 py-3 text-sm"
        >
            No scheduled run is working on this host. A call still goes out when
            something changes, but one that fails is only tried again when the
            next change is made.
        </p>

        <section
            v-for="shown in added"
            :key="shown.id"
            class="grid gap-3 rounded-lg border-2 border-primary p-4"
            data-test="webhook-secret"
        >
            <h2
                :id="`webhook-secret-${shown.id}`"
                class="text-base"
                tabindex="-1"
            >
                Copy the signing secret of {{ shown.name }}
            </h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                It won't be shown again. The service uses it to check that a
                call comes from this site. If you lose it, delete the webhook
                and add it again.
            </p>
            <div class="flex max-w-3xl flex-wrap items-center gap-2">
                <Input
                    :model-value="shown.secret"
                    readonly
                    class="min-w-0 flex-[1_1_16rem] font-mono"
                    :aria-label="`Signing secret of ${shown.name}`"
                    @focus="($event.target as HTMLInputElement).select()"
                />
                <Button type="button" @click="copy(shown.secret)">
                    <Copy />
                    Copy
                </Button>
                <Button type="button" variant="ghost" @click="close(shown.id)">
                    I have copied it
                </Button>
            </div>
        </section>

        <ul v-if="webhooks.length > 0" class="divide-y rounded-lg border">
            <li
                v-for="webhook in webhooks"
                :key="webhook.id"
                class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 px-4 py-3"
                :data-test="`webhook-${webhook.id}`"
            >
                <div class="min-w-0 flex-[1_1_20rem] text-sm">
                    <p class="font-medium break-words">
                        {{ webhook.name }}
                        <span class="font-normal text-muted-foreground">
                            {{ webhook.host }}
                        </span>
                    </p>
                    <p
                        :class="
                            webhook.lastError
                                ? 'text-destructive'
                                : 'text-muted-foreground'
                        "
                    >
                        {{ lastCall(webhook) }}
                    </p>
                    <p v-if="next(webhook)" class="text-muted-foreground">
                        {{ next(webhook) }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <template v-if="deleting === webhook.id">
                        <Button
                            variant="destructive"
                            size="sm"
                            :aria-label="`Delete ${webhook.name} for good`"
                            :disabled="busy === webhook.id"
                            @click="remove(webhook)"
                        >
                            Delete for good
                        </Button>
                        <Button
                            :id="`webhook-keep-${webhook.id}`"
                            variant="secondary"
                            size="sm"
                            :aria-label="`Keep ${webhook.name}`"
                            @click="keep(webhook.id)"
                        >
                            Keep
                        </Button>
                    </template>
                    <template v-else>
                        <template v-if="can('keys.create')">
                            <Button
                                variant="secondary"
                                size="sm"
                                :aria-label="`Send a test to ${webhook.name}`"
                                :disabled="busy === webhook.id"
                                @click="sendTest(webhook)"
                            >
                                Send a test
                            </Button>
                            <Button
                                variant="secondary"
                                size="sm"
                                :aria-label="`${webhook.active ? 'Switch off' : 'Switch on'} ${webhook.name}`"
                                :disabled="busy === webhook.id"
                                @click="toggle(webhook)"
                            >
                                {{
                                    webhook.active ? 'Switch off' : 'Switch on'
                                }}
                            </Button>
                        </template>
                        <Button
                            v-if="can('keys.revoke')"
                            :id="`webhook-delete-${webhook.id}`"
                            variant="ghost"
                            size="sm"
                            :aria-label="`Delete ${webhook.name}`"
                            @click="ask(webhook.id)"
                        >
                            Delete
                        </Button>
                    </template>
                </div>
            </li>
        </ul>
        <p v-else class="text-sm text-muted-foreground">
            No service is called yet.
        </p>

        <template v-if="can('keys.create')">
            <p v-if="full" class="text-sm text-muted-foreground">
                A site can have {{ most }} webhooks. Delete one to add another.
            </p>
            <form
                v-else
                class="grid max-w-3xl items-start gap-3 sm:grid-cols-[14rem_minmax(0,1fr)_auto]"
                @submit.prevent="add"
            >
                <div class="grid gap-1">
                    <Label for="webhook-name">Name</Label>
                    <Input
                        id="webhook-name"
                        v-model="form.name"
                        maxlength="100"
                        required
                    />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-1">
                    <Label for="webhook-url">Address</Label>
                    <Input
                        id="webhook-url"
                        v-model="form.url"
                        type="url"
                        placeholder="https://"
                        maxlength="2000"
                        autocomplete="off"
                        required
                    />
                    <InputError :message="form.errors.url" />
                </div>
                <Button
                    type="submit"
                    class="sm:mt-6"
                    :disabled="form.processing"
                >
                    Add
                </Button>
            </form>
        </template>
    </PageBody>
</template>
