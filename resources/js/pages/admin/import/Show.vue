<script setup lang="ts">
import { Head, router, useForm, useHttp, usePage } from '@inertiajs/vue3';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { errorsFor, otherError } from '@/lib/importErrors';
import { destroy, index, start, step, undo } from '@/routes/admin/import';

type Model = {
    id: number;
    label: string;
    fields: { key: string; label: string; type: string }[];
};

const props = defineProps<{
    import: {
        id: number;
        fileName: string;
        status: string;
        error: string | null;
        source: string;
    };
    summary: {
        types: { type: string; count: number; label: string; slug: string }[];
        categories: number;
        tags: number;
        authors: string[];
        media: number;
        hosts: string[];
        sourceHost: string;
    };
    progress: {
        waiting: number;
        done: number;
        skipped: number;
        failed: number;
    };
    report: {
        id: number;
        title: string;
        type: string;
        failed: boolean;
        notes: string[];
    }[];
    models: Model[];
    sources: Record<string, { label: string; accepts: string[] }>;
    can: { createModels: boolean; upload: boolean };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Import', href: index() }],
    },
});

const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
// The kinds of content in the last start, in the order they went.
const sent = ref<string[]>([]);

// One row of choices for each kind of content in the export.
const choices = reactive(
    props.summary.types.map((type) => ({
        type: type.type,
        count: type.count,
        include: type.type === 'post' || type.type === 'page',
        target: props.can.createModels ? 'new' : '',
        label: type.label,
        slug: type.slug,
        mapping: {} as Record<string, string>,
    })),
);

const media = ref(false);
const hosts = ref<string[]>(
    props.summary.hosts.filter((host) => host === props.summary.sourceHost),
);

const model = (target: string) =>
    props.models.find((candidate) => String(candidate.id) === target);

const fieldsFor = (target: string, source: string) =>
    model(target)?.fields.filter((field) =>
        props.sources[source].accepts.includes(field.type),
    ) ?? [];

// Picking an existing model starts with the fields whose names match.
const pickTarget = (choice: (typeof choices)[number], target: string) => {
    choice.target = target;
    choice.mapping = {};

    for (const source of Object.keys(props.sources)) {
        const match = fieldsFor(target, source).find(
            (field) => field.key === source,
        );

        choice.mapping[source] = match?.key ?? 'none';
    }
};

const toggleHost = (host: string, on: boolean) => {
    hosts.value = on
        ? [...hosts.value, host]
        : hosts.value.filter((other) => other !== host);
};

const form = useForm({});

const submit = () => {
    const included = choices.filter((choice) => choice.include);
    sent.value = included.map((choice) => choice.type);

    form.transform(() => ({
        types: included.map((choice) =>
            choice.target === 'new'
                ? {
                      type: choice.type,
                      label: choice.label,
                      slug: choice.slug,
                  }
                : {
                      type: choice.type,
                      model_id: Number(choice.target) || null,
                      mapping: Object.fromEntries(
                          Object.entries(choice.mapping).filter(
                              ([, key]) => key !== 'none',
                          ),
                      ),
                  },
        ),
        media: media.value,
        hosts: media.value ? hosts.value : [],
    })).post(start.url(props.import.id), { preserveScroll: true });
};

const active = computed(() =>
    ['scanning', 'importing', 'undoing'].includes(props.import.status),
);
const total = computed(
    () =>
        props.progress.waiting +
        props.progress.done +
        props.progress.skipped +
        props.progress.failed,
);

type Step = {
    status: string;
    busy: boolean;
    waiting: number;
    read: number;
};

const http = useHttp();
const read = ref(0);
const waiting = ref(props.progress.waiting);
const lostContact = ref(false);
let driving = false;
let left = false;

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

const STOPPED =
    'The server stopped answering, so the import is paused here. The scheduled background run may carry on by itself.';

// What a screen reader is told. It leaves out the counts, which change with
// every step and would have it talking without a break.
const announced = computed(() => {
    if (!active.value) {
        return '';
    }

    if (lostContact.value) {
        return STOPPED;
    }

    return {
        scanning: 'Reading the file.',
        importing: 'Importing.',
        undoing: 'Moving the entries to the trash.',
    }[props.import.status];
});

// One slice of work per request, each well inside a shared host's time
// limit. A request the host killed is simply asked again.
const drive = async () => {
    if (driving) {
        return;
    }

    driving = true;
    lostContact.value = false;
    const began = props.import.status;
    let failures = 0;

    while (!left) {
        try {
            const result = (await http.post(step.url(props.import.id))) as Step;
            failures = 0;
            read.value = result.read;
            waiting.value = result.waiting;

            if (result.status !== began) {
                break;
            }

            if (result.busy) {
                await sleep(2000);
            }
        } catch {
            if (++failures >= 5) {
                lostContact.value = true;
                driving = false;

                return;
            }

            await sleep(3000);
        }
    }

    driving = false;

    if (!left) {
        // The choices form is built from props, so the page starts over.
        router.visit(window.location.href, { preserveState: false });
    }
};

onMounted(() => active.value && drive());
onBeforeUnmount(() => (left = true));
watch(active, (on) => on && drive());

const undoing = () => {
    left = true;
    router.post(undo.url(props.import.id), {}, { preserveState: false });
};

const forget = () => {
    left = true;
    router.delete(destroy.url(props.import.id));
};
</script>

<template>
    <Head :title="`Import of ${props.import.fileName}`" />

    <PageBody>
        <PageHeader
            :title="props.import.fileName"
            :description="
                props.import.source
                    ? `An export of ${props.import.source}`
                    : undefined
            "
        >
            <template #actions>
                <Dialog
                    v-if="
                        ['done', 'importing'].includes(props.import.status) &&
                        props.progress.done > 0
                    "
                >
                    <DialogTrigger as-child>
                        <Button variant="outline">Undo this import</Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Undo this import?</DialogTitle>
                            <DialogDescription>
                                Every entry this import made is moved to the
                                trash. Models and files stay.
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button variant="secondary">Cancel</Button>
                            </DialogClose>
                            <Button variant="destructive" @click="undoing">
                                Undo the import
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
                <Dialog v-if="props.import.status !== 'undoing'">
                    <DialogTrigger as-child>
                        <Button variant="ghost">Remove from list</Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Remove this import from the list?
                            </DialogTitle>
                            <DialogDescription>
                                Its entries stay, and you can no longer undo it.
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button variant="secondary">Cancel</Button>
                            </DialogClose>
                            <Button variant="destructive" @click="forget">
                                Remove
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </template>
        </PageHeader>

        <Alert v-if="props.import.status === 'failed'" variant="destructive">
            <AlertTitle>This file could not be read</AlertTitle>
            <AlertDescription>{{ props.import.error }}</AlertDescription>
        </Alert>

        <p class="sr-only" role="status">{{ announced }}</p>
        <div v-if="active" class="space-y-2">
            <template v-if="lostContact">
                <p class="text-sm">{{ STOPPED }}</p>
                <Button size="sm" @click="drive">Try again</Button>
            </template>
            <template v-else>
                <p class="flex items-center gap-2 text-sm">
                    <Spinner />
                    <span v-if="props.import.status === 'scanning'">
                        Reading the file. {{ read }} items read so far.
                    </span>
                    <span v-else-if="props.import.status === 'importing'">
                        Importing. {{ waiting }} of {{ total }} left.
                    </span>
                    <span v-else>Moving the entries to the trash.</span>
                </p>
                <p class="text-sm text-muted-foreground">
                    Keep this page open to finish sooner. If you leave, the
                    scheduled background run carries on slowly.
                </p>
            </template>
        </div>

        <p v-if="props.import.status === 'done'" class="text-sm">
            Finished. {{ props.progress.done }} brought in,
            {{ props.progress.skipped }} already here and
            {{ props.progress.failed }} failed.
        </p>
        <p v-if="props.import.status === 'undone'" class="text-sm">
            Undone. The entries are in the trash of their models.
        </p>

        <form
            v-if="props.import.status === 'ready'"
            class="max-w-3xl space-y-6"
            @submit.prevent="submit"
        >
            <p class="text-sm text-muted-foreground">
                The file holds {{ props.summary.categories }} categories,
                {{ props.summary.tags }} tags,
                {{ props.summary.authors.length }} authors and
                {{ props.summary.media }} attached files.
            </p>

            <fieldset
                v-for="choice in choices"
                :key="choice.type"
                class="space-y-3 border-t pt-3"
            >
                <label class="flex items-center gap-2 text-sm font-medium">
                    <Checkbox v-model="choice.include" />
                    {{ choice.label }}
                    <span class="font-normal text-muted-foreground">
                        {{ choice.count }} in the file
                    </span>
                </label>

                <div v-if="choice.include" class="space-y-3 pl-6">
                    <Select
                        :model-value="choice.target"
                        @update:model-value="
                            (value) => pickTarget(choice, String(value))
                        "
                    >
                        <SelectTrigger
                            class="w-72"
                            :aria-label="`Model for ${choice.label}`"
                        >
                            <SelectValue placeholder="Pick a model" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-if="props.can.createModels"
                                value="new"
                            >
                                A new model
                            </SelectItem>
                            <SelectItem
                                v-for="candidate in props.models"
                                :key="candidate.id"
                                :value="String(candidate.id)"
                            >
                                {{ candidate.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>

                    <div
                        v-if="choice.target === 'new'"
                        class="flex flex-wrap gap-3"
                    >
                        <div class="grid w-56 content-start gap-1">
                            <label
                                class="grid gap-1 text-xs text-muted-foreground"
                            >
                                Name
                                <Input v-model="choice.label" />
                            </label>
                            <InputError
                                :message="
                                    errorsFor(errors, sent, choice.type).label
                                "
                            />
                        </div>
                        <div class="grid w-56 content-start gap-1">
                            <label
                                class="grid gap-1 text-xs text-muted-foreground"
                            >
                                Address name
                                <Input v-model="choice.slug" />
                            </label>
                            <InputError
                                :message="
                                    errorsFor(errors, sent, choice.type).slug
                                "
                            />
                        </div>
                    </div>

                    <div
                        v-else-if="model(choice.target)"
                        class="grid gap-x-6 gap-y-2 sm:grid-cols-2"
                    >
                        <div
                            v-for="(source, key) in props.sources"
                            :key="key"
                            class="flex items-center justify-between gap-2 text-sm"
                        >
                            <span>{{ source.label }}</span>
                            <Select v-model="choice.mapping[key]">
                                <SelectTrigger
                                    class="w-44"
                                    :aria-label="`Field for ${source.label}`"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        Leave out
                                    </SelectItem>
                                    <SelectItem
                                        v-for="field in fieldsFor(
                                            choice.target,
                                            String(key),
                                        )"
                                        :key="field.key"
                                        :value="field.key"
                                    >
                                        {{ field.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                </div>
            </fieldset>

            <fieldset
                v-if="props.can.upload && props.summary.media > 0"
                class="space-y-3 border-t pt-3"
            >
                <label class="flex items-center gap-2 text-sm font-medium">
                    <Checkbox v-model="media" />
                    Copy the files from the old site
                </label>
                <div v-if="media" class="space-y-2 pl-6">
                    <p class="text-sm text-muted-foreground">
                        StarSystem will download from the places ticked here.
                        Keep the old site online until this finishes.
                    </p>
                    <label
                        v-for="host in props.summary.hosts"
                        :key="host"
                        class="flex items-center gap-2 text-sm"
                    >
                        <Checkbox
                            :model-value="hosts.includes(host)"
                            @update:model-value="
                                (on) => toggleHost(host, on === true)
                            "
                        />
                        {{ host }}
                    </label>
                </div>
            </fieldset>

            <InputError :message="otherError(errors)" />
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                Start the import
            </Button>
        </form>

        <section v-if="props.report.length" class="space-y-2">
            <h2 class="text-sm font-medium">What to check by hand</h2>
            <ul class="divide-y border-y text-sm">
                <li v-for="row in props.report" :key="row.id" class="py-2">
                    <p>
                        {{ row.title }}
                        <span class="text-muted-foreground">
                            {{ row.type }}
                        </span>
                        <span v-if="row.failed" class="text-destructive">
                            not imported
                        </span>
                    </p>
                    <p
                        v-for="note in row.notes"
                        :key="note"
                        class="text-muted-foreground"
                    >
                        {{ note }}
                    </p>
                </li>
            </ul>
        </section>
    </PageBody>
</template>
