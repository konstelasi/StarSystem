<script setup lang="ts">
import { Head, Link, setLayoutProps, useForm } from '@inertiajs/vue3';
import { Save } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import ModuleToolChoices from '@/components/keys/ModuleToolChoices.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import AbilityChoice from '@/components/roles/AbilityChoice.vue';
import ModelGrants from '@/components/roles/ModelGrants.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { keyPresets, presetFor } from '@/lib/keyPresets';
import { create, edit, index, show, store, update } from '@/routes/admin/keys';
import { index as modelsPage } from '@/routes/admin/models';
import type { KeyTool } from '@/types/keys';
import type { ModelAbilityRow, ModelChoice, RoleAbility } from '@/types/roles';

const { can } = useAbilities();

const props = defineProps<{
    /** Null while making a new key. */
    apiKey: { id: number; name: string; expires_on: string | null } | null;
    files: RoleAbility[];
    filesSelected: string[];
    models: ModelChoice[];
    modelRows: ModelAbilityRow[];
    modelSelected: Record<number, string[]>;
    /** The tools modules offer AI apps. */
    tools: KeyTool[];
    /** Today on the server, which decides when a day is over. */
    today: string;
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'API keys', href: index() },
        props.apiKey
            ? { title: props.apiKey.name, href: edit(props.apiKey.id) }
            : { title: 'New key', href: create() },
    ],
});

const inDays = (days: number) => {
    const date = new Date(`${props.today}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
};

const lifetime = ref(
    props.apiKey ? (props.apiKey.expires_on ? 'date' : 'never') : '365',
);
const picked = ref(props.apiKey?.expires_on ?? inDays(365));

const form = useForm({
    name: props.apiKey?.name ?? '',
    files: [...props.filesSelected],
    models: { ...props.modelSelected } as Record<number, string[]>,
    tools: Object.fromEntries(
        props.tools
            .filter((tool) => tool.ticked)
            .map((tool) => [tool.name, tool.mark]),
    ) as Record<string, string>,
    expires_on: null as string | null,
});

const expiresOn = computed(() => {
    if (lifetime.value === 'never') {
        return null;
    }

    return lifetime.value === 'date'
        ? picked.value
        : inDays(Number(lifetime.value));
});

const firstExpiry = expiresOn.value;

useLeaveGuard(computed(() => form.isDirty || expiresOn.value !== firstExpiry));

const preset = ref(keyPresets[0].id);
const presetModels = ref<number[]>([]);

function togglePresetModel(id: number, on: boolean) {
    presetModels.value = on
        ? [...presetModels.value, id]
        : presetModels.value.filter((model) => model !== id);
}

/** Ticks the set for the chosen models, leaving out what this person can't give. */
function fillIn() {
    const next = { ...form.models };

    for (const model of props.models) {
        if (!presetModels.value.includes(model.id)) {
            continue;
        }

        const given = presetFor(preset.value, model, props.modelRows);

        if (given.length > 0) {
            next[model.id] = given;
        }
    }

    form.models = next;
}

const limited = computed(() =>
    props.models.some((model) =>
        props.modelRows.some((row) => !model.held.includes(row.key)),
    ),
);

function submit() {
    form.transform((data) => ({ ...data, expires_on: expiresOn.value }));

    if (props.apiKey) {
        form.put(update(props.apiKey.id).url);
    } else {
        form.post(store().url);
    }
}
</script>

<template>
    <Head :title="apiKey ? `Edit ${apiKey.name}` : 'New API key'" />

    <PageBody>
        <PageHeader
            :title="apiKey ? `Edit ${apiKey.name}` : 'New API key'"
            :description="
                apiKey
                    ? 'The secret stays the same. The next request follows what you save here.'
                    : 'You get the secret on the next page, one time only.'
            "
        />

        <form class="grid gap-8" @submit.prevent="submit">
            <div class="grid max-w-3xl items-start gap-6 sm:grid-cols-2">
                <div class="grid gap-1.5">
                    <Label for="key-name">Name</Label>
                    <Input
                        id="key-name"
                        v-model="form.name"
                        maxlength="100"
                        placeholder="Booking form"
                        required
                    />
                    <p class="text-sm text-muted-foreground">
                        Name the app that uses it. Entries it creates show this
                        as their author.
                    </p>
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-1.5">
                    <Label for="key-lifetime">Expires</Label>
                    <Select v-model="lifetime">
                        <SelectTrigger id="key-lifetime" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="30">In 30 days</SelectItem>
                            <SelectItem value="90">In 90 days</SelectItem>
                            <SelectItem value="365">In a year</SelectItem>
                            <SelectItem value="date">
                                On a date you pick
                            </SelectItem>
                            <SelectItem value="never">Never</SelectItem>
                        </SelectContent>
                    </Select>
                    <Input
                        v-if="lifetime === 'date'"
                        v-model="picked"
                        type="date"
                        aria-label="Last day it works"
                        required
                    />
                    <InputError :message="form.errors.expires_on" />
                </div>
            </div>

            <section class="grid gap-4">
                <div class="space-y-1">
                    <h2 class="text-base">Content</h2>
                    <p class="max-w-prose text-sm text-muted-foreground">
                        Tick only what the app needs, model by model. A model
                        you add to the site later stays closed to this key until
                        you open it here.
                        <template v-if="limited">
                            What you can't do yourself is greyed out, because
                            nobody can give a key more than they hold.
                        </template>
                    </p>
                </div>

                <p
                    v-if="models.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    This site has no models yet.
                    <Link
                        v-if="can('models.create')"
                        :href="modelsPage()"
                        class="text-foreground underline underline-offset-4"
                    >
                        Make one on the Models page
                    </Link>
                </p>
                <template v-else>
                    <div class="grid gap-3 rounded-lg bg-muted/50 p-4">
                        <div class="flex flex-wrap items-center gap-3">
                            <Label for="key-preset">Start from</Label>
                            <Select v-model="preset">
                                <SelectTrigger id="key-preset" class="w-64">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="set in keyPresets"
                                        :key="set.id"
                                        :value="set.id"
                                    >
                                        {{ set.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <Button
                                type="button"
                                variant="secondary"
                                :disabled="presetModels.length === 0"
                                @click="fillIn"
                            >
                                Fill in
                            </Button>
                        </div>
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            <Label
                                v-for="model in models"
                                :key="model.id"
                                class="flex items-center gap-2 font-normal"
                            >
                                <Checkbox
                                    :model-value="
                                        presetModels.includes(model.id)
                                    "
                                    @update:model-value="
                                        (on) =>
                                            togglePresetModel(
                                                model.id,
                                                on === true,
                                            )
                                    "
                                />
                                {{ model.label }}
                            </Label>
                        </div>
                        <p
                            v-if="preset === 'write-drafts'"
                            class="text-sm text-muted-foreground"
                        >
                            Suits an AI assistant. It can read everything and
                            write, and a person decides what goes online.
                        </p>
                    </div>

                    <ModelGrants
                        v-model="form.models"
                        :models="models"
                        :rows="modelRows"
                        :disabled="false"
                        empty="No access"
                        :unit="['permission', 'permissions']"
                    />
                </template>
                <InputError :message="form.errors.models" />
            </section>

            <section class="grid gap-3">
                <h2 class="text-base">Media</h2>
                <AbilityChoice
                    v-for="ability in files"
                    :key="ability.key"
                    :ability="ability"
                    :selected="form.files"
                    :disabled="false"
                    @update:selected="(next) => (form.files = next)"
                />
                <InputError :message="form.errors.files" />
            </section>

            <div v-if="tools.length > 0" class="grid gap-3">
                <ModuleToolChoices v-model="form.tools" :tools="tools" />
                <InputError :message="form.errors.tools" />
            </div>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">
                    <Spinner v-if="form.processing" />
                    <Save v-else />
                    {{ apiKey ? 'Save' : 'Create key' }}
                </Button>
                <Button variant="secondary" as-child>
                    <Link :href="apiKey ? show(apiKey.id) : index()"
                        >Cancel</Link
                    >
                </Button>
            </div>
        </form>
    </PageBody>
</template>
