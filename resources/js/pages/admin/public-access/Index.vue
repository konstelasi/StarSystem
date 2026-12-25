<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import OpenModelDialog from '@/components/public-access/OpenModelDialog.vue';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { shown } from '@/lib/publicAccess';
import type { PublicAccessModel } from '@/lib/publicAccess';
import { destroy, index } from '@/routes/admin/public-access';

defineProps<{
    models: PublicAccessModel[];
    editable: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Public access', href: index() }],
    },
});

/** The model the dialog is about. It stays while the dialog closes. */
const chosen = ref<PublicAccessModel | null>(null);
const asking = ref(false);

/** The model being made private, so its switch can't be used twice. */
const closing = ref<number | null>(null);

function ask(model: PublicAccessModel) {
    chosen.value = model;
    asking.value = true;
}

/** Opening a model asks first. Closing it doesn't, so a mistake stops at once. */
function toggle(model: PublicAccessModel, on: boolean) {
    if (on) {
        ask(model);

        return;
    }

    router.delete(destroy(model.id).url, {
        preserveScroll: true,
        onStart: () => (closing.value = model.id),
        onFinish: () => (closing.value = null),
    });
}
</script>

<template>
    <Head title="Public access" />

    <PageBody>
        <PageHeader
            title="Public access"
            description="Which models anyone can read without signing in. The website and the content API both follow this."
        />

        <p v-if="models.length === 0" class="text-sm text-muted-foreground">
            There are no models yet. Build one under Models first.
        </p>

        <ul v-else class="max-w-3xl divide-y rounded-lg border">
            <li
                v-for="model in models"
                :key="model.id"
                class="flex items-start justify-between gap-6 p-4"
                :data-test="`public-access-${model.id}`"
            >
                <div class="grid min-w-0 gap-1">
                    <h2 class="truncate text-sm font-medium">
                        {{ model.label }}
                    </h2>
                    <p v-if="model.problem" class="text-sm text-destructive">
                        This model was public and is private now.
                        {{ model.problem }}
                    </p>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ model.public ? shown(model) : 'Private' }}
                    </p>
                    <p
                        v-if="editable && !model.may_open"
                        class="text-xs text-muted-foreground"
                    >
                        You need to be able to view and publish its entries to
                        {{ model.public ? 'change this' : 'open it' }}.
                    </p>
                </div>

                <div v-if="editable" class="flex shrink-0 items-center gap-3">
                    <Button
                        v-if="model.public"
                        type="button"
                        variant="ghost"
                        size="sm"
                        :disabled="!model.may_open"
                        :aria-label="`Change what publishes an entry of ${model.label}`"
                        @click="ask(model)"
                    >
                        Change
                    </Button>
                    <Switch
                        :model-value="model.public"
                        :disabled="
                            closing === model.id ||
                            (!model.public && !model.may_open)
                        "
                        :aria-label="`${model.label} is open to everyone`"
                        @update:model-value="(on) => toggle(model, on === true)"
                    />
                </div>
                <span
                    v-else-if="model.public"
                    class="shrink-0 text-sm font-medium"
                    >Open to everyone</span
                >
            </li>
        </ul>

        <OpenModelDialog
            v-if="chosen !== null"
            v-model:open="asking"
            :model="chosen"
        />
    </PageBody>
</template>
