<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { AiError, askAi } from '@/lib/ai';
import { destroy, show, test, update } from '@/routes/admin/ai';
import { index as aiApps } from '@/routes/admin/ai-apps';
import { index as models } from '@/routes/admin/models';

type Provider = 'anthropic' | 'openai_compatible';

const props = defineProps<{
    connection: {
        provider: Provider;
        address: string | null;
        model: string;
        monthlyLimit: number;
        hasKey: boolean;
    } | null;
    suggested: { model: string; monthlyLimit: number };
    usage: { requests: number; inputTokens: number; outputTokens: number };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'AI help', href: show() }],
    },
});

const { can } = useAbilities();

const form = useForm({
    provider: (props.connection?.provider ?? 'anthropic') as Provider,
    address: props.connection?.address ?? '',
    api_key: '',
    model: props.connection?.model ?? props.suggested.model,
    monthly_limit:
        props.connection?.monthlyLimit ?? props.suggested.monthlyLimit,
});

/** The suggested name is Anthropic's, so it goes when another server is picked. */
watch(
    () => form.provider,
    (provider) => {
        if (provider === 'openai_compatible') {
            form.model = form.model === props.suggested.model ? '' : form.model;
        } else if (form.model === '') {
            form.model = props.suggested.model;
        }
    },
);

/** Whether the saved key still belongs to what the form says. */
const keepsKey = computed(
    () =>
        props.connection?.hasKey === true &&
        props.connection.provider === form.provider &&
        (form.provider === 'anthropic' ||
            props.connection.address === form.address.trim()),
);

function save() {
    result.value = null;
    form.put(update().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.api_key = '';
            form.address = props.connection?.address ?? '';
            form.defaults();
        },
    });
}

const testing = ref(false);
const result = ref<{
    ok: boolean;
    message: string;
    detail: string | null;
} | null>(null);

async function testConnection() {
    testing.value = true;
    result.value = null;

    try {
        const { message } = await askAi<{ message: string }>(test().url);
        result.value = { ok: true, message, detail: null };
        router.reload({ only: ['usage'] });
    } catch (error) {
        result.value = {
            ok: false,
            message:
                error instanceof Error ? error.message : 'The test failed.',
            detail: error instanceof AiError ? error.detail : null,
        };
    } finally {
        testing.value = false;
    }
}

const confirmingRemoval = ref(false);
const removing = ref(false);

function remove() {
    router.delete(destroy().url, {
        onStart: () => (removing.value = true),
        onSuccess: () => {
            confirmingRemoval.value = false;
            result.value = null;
        },
        onFinish: () => (removing.value = false),
    });
}

const count = (value: number) => value.toLocaleString();
</script>

<template>
    <Head title="AI help" />

    <PageBody>
        <PageHeader
            title="AI help"
            description="Suggests fields for a model, wording for an entry, blocks for an empty page and descriptions for pictures."
        >
            <template #badge>
                <Badge variant="secondary" class="font-normal">
                    {{ connection ? 'On' : 'Off' }}
                </Badge>
            </template>
        </PageHeader>

        <div class="grid max-w-5xl items-start gap-8 lg:grid-cols-[1fr_19rem]">
            <form class="grid gap-6" @submit.prevent="save">
                <p class="text-sm">
                    This needs a key from the provider. A ChatGPT or Claude
                    subscription doesn't include one. If you have a
                    subscription, you can
                    <Link
                        v-if="can('keys.view')"
                        :href="aiApps()"
                        class="underline underline-offset-4"
                    >
                        connect the app to this site
                    </Link>
                    <template v-else>connect the app to this site</template>
                    so it works on your entries, or have it write a model with
                    <Link
                        v-if="can('models.import')"
                        :href="models()"
                        class="underline underline-offset-4"
                    >
                        Import on the Models page</Link
                    ><template v-else>Import on the Models page</template>.
                </p>

                <RadioGroup
                    v-model="form.provider"
                    class="gap-0 divide-y rounded-md border"
                    aria-label="Provider"
                >
                    <Label class="flex items-start gap-3 p-3 font-normal">
                        <RadioGroupItem value="anthropic" class="mt-0.5" />
                        <span>
                            <span class="font-medium">Anthropic</span>
                            <span class="block text-sm text-muted-foreground">
                                Needs a key from an Anthropic Console account.
                            </span>
                        </span>
                    </Label>
                    <Label class="flex items-start gap-3 p-3 font-normal">
                        <RadioGroupItem
                            value="openai_compatible"
                            class="mt-0.5"
                        />
                        <span>
                            <span class="font-medium">Another server</span>
                            <span class="block text-sm text-muted-foreground">
                                Any service that speaks the OpenAI chat format,
                                or a model you run yourself.
                            </span>
                        </span>
                    </Label>
                </RadioGroup>
                <InputError :message="form.errors.provider" />

                <div
                    v-if="form.provider === 'openai_compatible'"
                    class="grid gap-1.5"
                >
                    <Label for="ai-address">Address</Label>
                    <Input
                        id="ai-address"
                        v-model="form.address"
                        type="url"
                        inputmode="url"
                        autocomplete="off"
                        spellcheck="false"
                        placeholder="https://api.example.com/v1"
                    />
                    <InputError :message="form.errors.address" />
                    <p class="text-xs text-muted-foreground">
                        The part before <code>/chat/completions</code>. An
                        address on a private network works only when the
                        server's settings allow it.
                    </p>
                </div>

                <div class="grid gap-1.5">
                    <Label for="ai-key">Key</Label>
                    <PasswordInput
                        id="ai-key"
                        v-model="form.api_key"
                        autocomplete="off"
                        spellcheck="false"
                        :placeholder="
                            keepsKey
                                ? 'A key is saved. Type here to replace it.'
                                : ''
                        "
                    />
                    <InputError :message="form.errors.api_key" />
                    <p class="text-xs text-muted-foreground">
                        <template v-if="connection?.hasKey && !keepsKey">
                            The saved key is only for the provider it was saved
                            with, so it is deleted when you save this change.
                        </template>
                        <template v-else>
                            It is stored encrypted and never shown again.
                        </template>
                        <template v-if="form.provider === 'openai_compatible'">
                            Leave it empty if your server asks for none.
                        </template>
                    </p>
                </div>

                <div class="grid gap-6 sm:grid-cols-[1fr_10rem]">
                    <div class="grid content-start gap-1.5">
                        <Label for="ai-model">Model</Label>
                        <Input
                            id="ai-model"
                            v-model="form.model"
                            autocomplete="off"
                            spellcheck="false"
                        />
                        <InputError :message="form.errors.model" />
                        <p class="text-xs text-muted-foreground">
                            The name as the provider writes it. A smaller model
                            usually costs less and answers sooner. Describing
                            pictures needs one that can see them.
                        </p>
                    </div>
                    <div class="grid content-start gap-1.5">
                        <Label for="ai-limit">Requests a month</Label>
                        <Input
                            id="ai-limit"
                            v-model="form.monthly_limit"
                            type="number"
                            min="1"
                            max="1000000"
                        />
                        <InputError :message="form.errors.monthly_limit" />
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button type="submit" :disabled="form.processing">
                        <Spinner v-if="form.processing" />
                        Save
                    </Button>
                    <template v-if="connection">
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="testing || form.isDirty"
                            @click="testConnection"
                        >
                            <Spinner v-if="testing" />
                            Test connection
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            class="text-destructive"
                            @click="confirmingRemoval = true"
                        >
                            Turn off and delete the key
                        </Button>
                    </template>
                </div>

                <div aria-live="polite">
                    <div
                        v-if="result"
                        class="border-l-2 pl-3 text-sm"
                        :class="
                            result.ok ? 'border-primary' : 'border-destructive'
                        "
                    >
                        <p>{{ result.message }}</p>
                        <p
                            v-if="result.detail"
                            class="mt-1 break-words text-muted-foreground"
                        >
                            The provider said "{{ result.detail }}"
                        </p>
                    </div>
                </div>
            </form>

            <aside class="grid gap-6 text-sm">
                <section class="grid gap-2">
                    <h2 class="text-base">What is sent, and where</h2>
                    <p>
                        While this is on, asking for help sends the text or
                        picture in question to the provider you connect here,
                        together with the names of its model and field.
                    </p>
                    <p class="text-muted-foreground">
                        Nothing is sent until a person asks, and never more than
                        they can see themselves. The provider's own terms decide
                        how long it keeps what it gets. StarSystem keeps a count
                        and no copy of the question or the answer.
                    </p>
                </section>

                <section class="grid gap-1 border-t pt-4">
                    <h2 class="text-base">This month</h2>
                    <p class="tabular-nums">
                        {{ count(usage.requests)
                        }}<template v-if="connection">
                            of {{ count(connection.monthlyLimit) }}</template
                        >
                        requests
                    </p>
                    <p class="text-muted-foreground tabular-nums">
                        {{ count(usage.inputTokens) }} tokens sent and
                        {{ count(usage.outputTokens) }} received. A token is a
                        piece of a word, and providers charge by it.
                    </p>
                </section>
            </aside>
        </div>

        <Dialog v-model:open="confirmingRemoval">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Turn off AI help?</DialogTitle>
                    <DialogDescription>
                        The connection and its key are deleted from this site.
                        The key itself still works until you cancel it at the
                        provider.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        :disabled="removing"
                        @click="remove"
                    >
                        Turn off
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </PageBody>
</template>
