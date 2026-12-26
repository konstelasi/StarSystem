<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plug } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import ModuleToolChoices from '@/components/keys/ModuleToolChoices.vue';
import PageBody from '@/components/PageBody.vue';
import AbilityChoice from '@/components/roles/AbilityChoice.vue';
import ModelGrants from '@/components/roles/ModelGrants.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { keyPresets, presetFor } from '@/lib/keyPresets';
import { relativeTime } from '@/lib/time';
import { store } from '@/routes/admin/connect';
import type { KeyTool } from '@/types/keys';
import type { ModelAbilityRow, ModelChoice, RoleAbility } from '@/types/roles';

type Renewable = {
    id: number;
    name: string;
    lastUsedAt: string | null;
    files: string[];
    models: Record<number, string[]>;
    /** Names of the tools of modules it may still use. */
    tools: string[];
};

const props = defineProps<{
    /** The id of what the app asked for, which waits in the session. */
    request: string;
    siteName: string;
    app: {
        name: string;
        host: string;
        /** The host the browser is sent to afterwards. */
        goesTo: string;
        onThisComputer: boolean;
    };
    /** A name for the key that no other key has. */
    keyName: string;
    renewable: Renewable[];
    models: ModelChoice[];
    modelRows: ModelAbilityRow[];
    files: RoleAbility[];
    tools: KeyTool[];
}>();

const NEW = 'new';
const goesOnWith = ref(
    props.renewable.length > 0 ? String(props.renewable[0].id) : NEW,
);

/** What a connection had, as far as this person may still give it. */
function had(key: Renewable) {
    const models: Record<number, string[]> = {};

    for (const model of props.models) {
        const kept = (key.models[model.id] ?? []).filter((ability) =>
            model.held.includes(ability),
        );

        if (kept.length > 0) {
            models[model.id] = kept;
        }
    }

    return {
        name: key.name,
        files: props.files
            .filter((file) => file.held && key.files.includes(file.key))
            .map((file) => file.key),
        models,
        tools: Object.fromEntries(
            props.tools
                .filter((tool) => tool.held && key.tools.includes(tool.name))
                .map((tool) => [tool.name, tool.mark]),
        ) as Record<string, string>,
    };
}

const form = useForm({
    days: '90',
    ...(props.renewable.length > 0
        ? had(props.renewable[0])
        : {
              name: props.keyName,
              files: [] as string[],
              models: {} as Record<number, string[]>,
              tools: {} as Record<string, string>,
          }),
});

function goOnWith(choice: unknown) {
    goesOnWith.value = String(choice);
    const key = props.renewable.find(
        (item) => String(item.id) === goesOnWith.value,
    );

    Object.assign(
        form,
        key
            ? had(key)
            : { name: props.keyName, files: [], models: {}, tools: {} },
    );
}

const preset = ref('write-drafts');

const hints: Record<string, string> = {
    'read-published': 'It sees what visitors see, and can change nothing.',
    'read-all': 'It also sees drafts, and can change nothing.',
    'write-drafts':
        'It sees everything on these models and writes drafts. A person decides what goes online.',
    manage: 'It can change, publish and trash any entry on these models without a person looking first.',
};

/** Fills a model in again when the set changes, and leaves the others closed. */
function pickPreset(id: unknown) {
    preset.value = String(id);

    const next: Record<number, string[]> = {};

    for (const model of props.models) {
        const given = presetFor(preset.value, model, props.modelRows);

        if (form.models[model.id] !== undefined && given.length > 0) {
            next[model.id] = given;
        }
    }

    form.models = next;
}

function toggle(model: ModelChoice, on: boolean) {
    const next = { ...form.models };

    if (on) {
        next[model.id] = presetFor(preset.value, model, props.modelRows);
    } else {
        delete next[model.id];
    }

    form.models = next;
}

/** Whether this person can give anything of the chosen set for a model. */
const offers = (model: ModelChoice) =>
    presetFor(preset.value, model, props.modelRows).length > 0;

const nothingTicked = computed(
    () =>
        Object.keys(form.models).length === 0 &&
        form.files.length === 0 &&
        Object.keys(form.tools).length === 0,
);

const leaving = ref(false);

function connect() {
    form.transform((data) => ({
        ...data,
        request: props.request,
        days: Number(data.days),
        renews: goesOnWith.value === NEW ? null : Number(goesOnWith.value),
    })).post(store().url, { preserveScroll: true });
}

function cancel() {
    router.post(
        store().url,
        { request: props.request, cancel: true },
        { onStart: () => (leaving.value = true) },
    );
}
</script>

<template>
    <Head :title="`Connect ${app.host}`">
        <meta head-key="referrer" name="referrer" content="no-referrer" />
    </Head>

    <PageBody>
        <header class="grid max-w-2xl gap-2">
            <h1 class="text-3xl font-semibold tracking-tight break-all">
                {{ app.host }}
            </h1>
            <p>
                This app calls itself {{ app.name }} and wants to work with the
                content of {{ siteName }}.
            </p>
            <p class="text-sm text-muted-foreground">
                <template v-if="app.onThisComputer">
                    When you connect it, your browser goes to a program on this
                    computer. The site can't check which program that is.
                </template>
                <template v-else>
                    When you connect it, your browser goes to
                    <span class="font-medium text-foreground">{{
                        app.goesTo
                    }}</span
                    >.
                </template>
            </p>
        </header>

        <p
            class="max-w-2xl border-l-4 border-warning-line bg-warning-wash px-4 py-3 text-sm text-warning"
        >
            Only go on if you started this yourself, in the app, a moment ago.
        </p>

        <form class="grid max-w-3xl gap-8" @submit.prevent="connect">
            <RadioGroup
                v-if="renewable.length > 0"
                :model-value="goesOnWith"
                class="grid gap-3"
                aria-label="Connect again"
                @update:model-value="goOnWith"
            >
                <Label
                    v-for="key in renewable"
                    :key="key.id"
                    class="flex items-start gap-3 font-normal"
                >
                    <RadioGroupItem :value="String(key.id)" />
                    <span>
                        Renew {{ key.name }}
                        <span class="block text-muted-foreground">
                            {{
                                key.lastUsedAt
                                    ? `Last used ${relativeTime(key.lastUsedAt)}.`
                                    : 'Never used.'
                            }}
                            The app stays the author of what it wrote, and its
                            old access ends.
                        </span>
                    </span>
                </Label>
                <Label class="flex items-start gap-3 font-normal">
                    <RadioGroupItem :value="NEW" />
                    <span>
                        Connect it as another app
                        <span class="block text-muted-foreground">
                            For a second account in the same app. What is
                            connected already goes on working.
                        </span>
                    </span>
                </Label>
                <InputError
                    :message="(form.errors as Record<string, string>).renews"
                />
            </RadioGroup>

            <section class="grid gap-5">
                <h2 class="text-base">What it may do</h2>

                <p
                    v-if="models.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    This site has no models yet.
                    <template v-if="tools.length > 0">
                        You can still give it tools from modules, under "Change
                        single permissions".
                    </template>
                    <template v-else>
                        So there is nothing to give it. Build one first, then
                        connect the app again.
                    </template>
                </p>
                <template v-else>
                    <RadioGroup
                        :model-value="preset"
                        class="grid gap-x-8 gap-y-3 sm:grid-cols-2"
                        aria-label="Start from"
                        @update:model-value="pickPreset"
                    >
                        <Label
                            v-for="set in keyPresets"
                            :key="set.id"
                            class="flex items-start gap-3 font-normal"
                        >
                            <RadioGroupItem :value="set.id" />
                            <span>
                                {{ set.label }}
                                <span class="block text-muted-foreground">
                                    {{ hints[set.id] }}
                                </span>
                            </span>
                        </Label>
                    </RadioGroup>

                    <fieldset class="grid gap-3 rounded-lg bg-muted/50 p-4">
                        <legend class="sr-only">Models it may use</legend>
                        <p class="text-sm" aria-hidden="true">
                            On these models
                        </p>
                        <div class="flex flex-wrap gap-x-6 gap-y-3">
                            <Label
                                v-for="model in models"
                                :key="model.id"
                                class="flex items-center gap-2 font-normal"
                            >
                                <Checkbox
                                    :model-value="
                                        form.models[model.id] !== undefined
                                    "
                                    :disabled="
                                        !offers(model) &&
                                        form.models[model.id] === undefined
                                    "
                                    @update:model-value="
                                        (on) => toggle(model, on === true)
                                    "
                                />
                                {{ model.label }}
                            </Label>
                        </div>
                    </fieldset>
                </template>
                <InputError
                    :message="(form.errors as Record<string, string>).models"
                />
                <InputError
                    :message="(form.errors as Record<string, string>).tools"
                />

                <Collapsible>
                    <CollapsibleTrigger
                        class="text-sm underline underline-offset-4"
                    >
                        Change single permissions
                    </CollapsibleTrigger>
                    <CollapsibleContent class="grid gap-5 pt-4">
                        <ModelGrants
                            v-if="models.length > 0"
                            v-model="form.models"
                            :models="models"
                            :rows="modelRows"
                            :disabled="false"
                            empty="No access"
                            :unit="['permission', 'permissions']"
                        />
                        <div class="grid gap-3">
                            <h3 class="text-sm font-medium">Media</h3>
                            <AbilityChoice
                                v-for="ability in files"
                                :key="ability.key"
                                :ability="ability"
                                :selected="form.files"
                                :disabled="false"
                                @update:selected="(next) => (form.files = next)"
                            />
                            <p
                                class="max-w-prose text-sm text-muted-foreground"
                            >
                                An app that may upload can also copy a file from
                                any web address, and an app that was misled
                                could write something private into such an
                                address. Leave this closed unless you need it.
                            </p>
                        </div>
                        <ModuleToolChoices
                            v-model="form.tools"
                            :tools="tools"
                            heading="h3"
                        />
                    </CollapsibleContent>
                </Collapsible>
            </section>

            <div class="grid gap-6 sm:grid-cols-[2fr_1fr]">
                <div class="grid content-start gap-1.5">
                    <Label for="app-name">Name on this site</Label>
                    <Input
                        id="app-name"
                        v-model="form.name"
                        maxlength="100"
                        required
                    />
                    <p class="text-sm text-muted-foreground">
                        Entries it writes show this as their author.
                    </p>
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid content-start gap-1.5">
                    <Label for="app-days">Stays connected for</Label>
                    <Select v-model="form.days">
                        <SelectTrigger id="app-days" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="30">30 days</SelectItem>
                            <SelectItem value="90">90 days</SelectItem>
                            <SelectItem value="365">One year</SelectItem>
                        </SelectContent>
                    </Select>
                    <p class="text-sm text-muted-foreground">
                        After that the app asks you to sign in again.
                    </p>
                    <InputError :message="form.errors.days" />
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing || leaving || nothingTicked"
                >
                    <Spinner v-if="form.processing" />
                    <Plug v-else />
                    Connect
                </Button>
                <Button
                    type="button"
                    variant="secondary"
                    :disabled="form.processing || leaving"
                    @click="cancel"
                >
                    Cancel
                </Button>
                <p
                    v-if="nothingTicked && models.length > 0"
                    class="self-center text-sm text-muted-foreground"
                >
                    Tick at least one model first.
                </p>
            </div>
        </form>
    </PageBody>
</template>
