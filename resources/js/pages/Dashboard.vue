<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import HookSlot from '@/components/HookSlot.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { useAbilities } from '@/composables/useAbilities';
import { dashboard } from '@/routes';
import { create, index as entries } from '@/routes/admin/models/entries';

type Step = { key: string; title: string; text: string; url: string };
type NavModel = { id: number; label: string; group: string | null };
type Proposal = {
    id: number;
    key: string;
    model: string;
    title: string;
    url: string;
};

const props = defineProps<{ steps: Step[]; proposals: Proposal[] }>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: dashboard(),
            },
        ],
    },
});

const page = usePage();
const { can } = useAbilities();

/** The models this account may view, those with no group first. */
const groups = computed(() => {
    const models = (page.props.navModels as NavModel[] | undefined) ?? [];
    const found = new Map<string, NavModel[]>();

    for (const model of models) {
        const name = model.group ?? '';
        found.set(name, [...(found.get(name) ?? []), model]);
    }

    return [...found].sort(([a], [b]) => a.localeCompare(b));
});

const empty = computed(
    () =>
        props.proposals.length === 0 &&
        props.steps.length === 0 &&
        groups.value.length === 0,
);
</script>

<template>
    <Head title="Dashboard" />

    <PageBody>
        <PageHeader title="Dashboard" />

        <HookSlot name="dashboard" />

        <section v-if="proposals.length" class="max-w-3xl">
            <h2 class="mb-1 text-base">Waiting for you</h2>
            <ul class="divide-y border-b">
                <li
                    v-for="proposal in proposals"
                    :key="proposal.id"
                    class="flex items-center justify-between gap-4 py-3"
                >
                    <span class="min-w-0 text-sm break-words">
                        {{ proposal.key }} suggests a change to "{{
                            proposal.title
                        }}" in {{ proposal.model }}.
                    </span>
                    <Button size="sm" variant="outline" as-child>
                        <Link
                            :href="proposal.url"
                            :aria-label="`Look at the change to ${proposal.title}`"
                        >
                            Look at it
                        </Link>
                    </Button>
                </li>
            </ul>
        </section>

        <section
            v-if="steps.length"
            class="max-w-3xl"
            :class="{ 'mt-4': proposals.length > 0 }"
        >
            <h2 class="mb-1 text-base">Next steps</h2>
            <ul class="divide-y border-b">
                <li v-for="step in steps" :key="step.key">
                    <Link
                        :href="step.url"
                        class="group flex items-center justify-between gap-4 py-3"
                    >
                        <span>
                            <span
                                class="block text-sm font-medium group-hover:underline"
                            >
                                {{ step.title }}
                            </span>
                            <span class="block text-sm text-muted-foreground">
                                {{ step.text }}
                            </span>
                        </span>
                        <ChevronRight
                            class="size-4 shrink-0 text-muted-foreground"
                        />
                    </Link>
                </li>
            </ul>
        </section>

        <section v-if="groups.length" class="mt-4 max-w-xl">
            <h2 class="text-base">Your content</h2>
            <div v-for="[name, models] in groups" :key="name" class="mt-2">
                <h3 v-if="name" class="mt-4 text-xs text-muted-foreground">
                    {{ name }}
                </h3>
                <ul class="divide-y">
                    <li
                        v-for="model in models"
                        :key="model.id"
                        class="flex items-center gap-2 py-1.5"
                    >
                        <span class="min-w-0 flex-1 truncate text-sm">
                            {{ model.label }}
                        </span>
                        <Button size="sm" variant="ghost" as-child>
                            <Link
                                :href="entries(model.id)"
                                :aria-label="`Open ${model.label}`"
                            >
                                Open
                            </Link>
                        </Button>
                        <Button
                            v-if="can('entries.create', model.id)"
                            size="sm"
                            variant="outline"
                            as-child
                        >
                            <Link
                                :href="create(model.id)"
                                :aria-label="`New entry in ${model.label}`"
                            >
                                New
                            </Link>
                        </Button>
                    </li>
                </ul>
            </div>
        </section>

        <p v-if="empty" class="text-sm text-muted-foreground">
            Nothing here is open to you yet. Ask whoever runs this site for
            access.
        </p>
    </PageBody>
</template>
