<script setup lang="ts">
import { Head, router, useForm, useHttp, usePage } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, Circle, RotateCcw } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import DatabaseCopyCard from '@/components/DatabaseCopyCard.vue';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { updates } from '@/routes/admin';
import { check, retry, start, step } from '@/routes/admin/updates';

type Status = 'running' | 'stalled' | 'done' | 'rolled_back' | 'failed';

type UpdateState = {
    status: Status;
    mode: 'update' | 'rollback';
    step: string | null;
    from: string;
    to: string | null;
    waiting: string | null;
    downloaded?: number | null;
    download_size?: number | null;
    error: string | null;
    failed_step: string | null;
    rollback_error: string | null;
    started_at: string;
    finished_at: string | null;
    database_changed?: boolean;
    kept?: string[];
    set_aside?: Record<string, string>;
};

type Incompatible = {
    kind: 'module' | 'theme';
    folder: string;
    name: string;
    version: string;
    requires: string;
    effect: string;
};

const props = defineProps<{
    current: string;
    latest: {
        release: {
            version: string;
            published_at: string | null;
            notes_url: string | null;
        } | null;
        error: string | null;
        warning: string | null;
        checkedAt: string | null;
    };
    available: boolean;
    incompatible: Incompatible[];
    composerModules: Record<string, string>;
    state: UpdateState | null;
    steps: { update: string[]; rollback: string[] };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Updates', href: updates() }],
    },
});

const labels: Record<string, string> = {
    download: 'Download and verify the new version',
    extract: 'Unpack it',
    check: 'Check it can run on this server',
    pause: 'Pause background work and show the maintenance page',
    swap: 'Put the new files in place',
    migrate: 'Update the database',
    bootstrap: 'Update the content engine',
    caches: 'Clear caches',
    finish: 'Bring the site back',
    restore: 'Put the previous files back',
};

const state = ref<UpdateState | null>(props.state);
const lostContact = ref(false);
const http = useHttp();
const page = usePage();
const startForm = useForm({ exported: false });
const checkForm = useForm({});

// The version is read as the button is pressed, since "Check again" can have
// found another one since the page opened.
const startUpdate = () =>
    startForm
        .transform((data) => ({
            ...data,
            version: props.latest.release?.version ?? '',
        }))
        .post(start.url(), { preserveScroll: true });

// Composer's modules share the libraries an update here would replace.
const updatesWithComposer = computed(
    () => Object.keys(props.composerModules).length > 0,
);

const active = computed(
    () =>
        state.value?.status === 'running' || state.value?.status === 'stalled',
);

const stepList = computed(() =>
    state.value?.mode === 'rollback'
        ? props.steps.rollback
        : props.steps.update,
);

const stepStatus = (name: string): 'done' | 'current' | 'todo' => {
    const current = state.value?.step;

    if (!current) {
        return 'done';
    }

    const list = stepList.value;

    if (list.indexOf(name) < list.indexOf(current)) {
        return 'done';
    }

    return name === current ? 'current' : 'todo';
};

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

type StepResponse = { state: UpdateState | null; busy: boolean };

// One step per request, each well inside a shared host's time limit. A
// request that fails outright (the host killed it, say) is retried: every
// step picks up where the last attempt stopped.
let driving = false;
let left = false;

const askForSteps = async () => {
    let failures = 0;
    lostContact.value = false;

    while (!left && state.value?.status === 'running') {
        try {
            const result = (await http.post(step.url())) as StepResponse;
            state.value = result.state;
            failures = 0;

            if (result.busy || result.state?.waiting) {
                await sleep(2000);
            }
        } catch {
            failures++;

            if (failures >= 5) {
                lostContact.value = true;

                return;
            }

            await sleep(3000);
        }
    }

    // Once the owner has moved on, a reload would hit that other page.
    if (!left && state.value?.status !== 'stalled') {
        // The version and the files behind this page may have changed.
        router.reload();
    }
};

const drive = async () => {
    if (driving) {
        return;
    }

    driving = true;

    try {
        await askForSteps();
    } finally {
        driving = false;
    }
};

const tryAgain = async () => {
    if (state.value?.status === 'stalled') {
        try {
            state.value = (
                (await http.post(retry.url())) as StepResponse
            ).state;
        } catch {
            lostContact.value = true;

            return;
        }
    }

    drive();
};

onMounted(() => {
    if (state.value?.status === 'running') {
        drive();
    }
});

onBeforeUnmount(() => (left = true));

// Pressing Update comes back to this same page, so the new state arrives as
// a prop and nothing is mounted again.
watch(
    () => props.state,
    (next) => {
        state.value = next;

        if (next?.status === 'running') {
            drive();
        }
    },
);

const formatTime = (iso: string) => new Date(iso).toLocaleString();
const megabytes = (bytes: number) => (bytes / 1048576).toFixed(1);
const updateError = computed(
    () => (page.props.errors as Record<string, string>).update,
);
</script>

<template>
    <Head title="Updates" />

    <PageBody class="max-w-3xl">
        <PageHeader
            title="Updates"
            description="Keep StarSystem on its latest version."
        />

        <Alert v-if="updateError" variant="destructive">
            <AlertTriangle />
            <AlertTitle>The update didn't start</AlertTitle>
            <AlertDescription>{{ updateError }}</AlertDescription>
        </Alert>

        <Alert v-if="state?.status === 'done'" data-test="update-done">
            <CheckCircle2 />
            <AlertTitle>Updated to {{ state.to }}</AlertTitle>
            <AlertDescription>
                StarSystem was updated from {{ state.from
                }}<template v-if="state.finished_at">
                    on {{ formatTime(state.finished_at) }}</template
                >.
                <template v-if="state.kept?.length">
                    <p>
                        You changed these files, so the update left yours in
                        place.
                    </p>
                    <ul class="font-mono text-xs break-all">
                        <li v-for="unit in state.kept" :key="unit">
                            {{ unit }}
                        </li>
                    </ul>
                    <p>
                        The new version's copies are in storage/app/update/new
                        until the next update starts. Compare them with yours
                        when you can.
                    </p>
                    <p v-if="state.kept.includes('.htaccess')">
                        Look at .htaccess first. It keeps private files such as
                        .env from being opened in a browser.
                    </p>
                </template>
                <p v-for="(target, unit) in state.set_aside" :key="unit">
                    You changed the default theme, and your copy doesn't support
                    this version. The site now shows the new default theme, and
                    yours is kept in {{ target }}.
                </p>
            </AlertDescription>
        </Alert>

        <Alert
            v-else-if="state?.status === 'rolled_back'"
            variant="destructive"
            data-test="update-rolled-back"
        >
            <RotateCcw />
            <AlertTitle>The update to {{ state.to }} was undone</AlertTitle>
            <AlertDescription>
                <p>
                    A step failed, so StarSystem put the files of version
                    {{ state.from }} back and your site is running again.
                </p>
                <p v-if="state.database_changed">
                    The database keeps what the new version added to it. Version
                    {{ state.from }} doesn't use those additions, and the next
                    update carries on from them.
                </p>
                <p v-else>The database was not changed.</p>
                <p class="font-mono text-xs break-all">{{ state.error }}</p>
            </AlertDescription>
        </Alert>

        <Alert
            v-else-if="state?.status === 'failed'"
            variant="destructive"
            data-test="update-failed"
        >
            <AlertTriangle />
            <AlertTitle
                >The update to {{ state.to }} didn't go ahead</AlertTitle
            >
            <AlertDescription>
                <p>Nothing on your site was changed.</p>
                <p class="font-mono text-xs break-all">{{ state.error }}</p>
            </AlertDescription>
        </Alert>

        <Card v-if="active && state">
            <CardHeader>
                <CardTitle>
                    {{
                        state.mode === 'rollback'
                            ? `Undoing the update to ${state.to}`
                            : `Updating to ${state.to}`
                    }}
                </CardTitle>
                <CardDescription>
                    Keep this page open until it finishes. Visitors see a
                    maintenance page for a minute or two.
                </CardDescription>
            </CardHeader>
            <CardContent class="flex flex-col gap-4">
                <ul class="grid gap-3 text-sm">
                    <li
                        v-for="name in stepList"
                        :key="name"
                        class="flex items-start gap-3"
                    >
                        <CheckCircle2
                            v-if="stepStatus(name) === 'done'"
                            class="mt-0.5 size-4 shrink-0 text-success"
                        />
                        <AlertTriangle
                            v-else-if="
                                stepStatus(name) === 'current' &&
                                state.status === 'stalled'
                            "
                            class="mt-0.5 size-4 shrink-0 text-destructive"
                        />
                        <Spinner
                            v-else-if="stepStatus(name) === 'current'"
                            class="mt-0.5 size-4 shrink-0"
                        />
                        <Circle
                            v-else
                            class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                        />
                        <div>
                            {{ labels[name] ?? name }}
                            <p
                                v-if="
                                    stepStatus(name) === 'current' &&
                                    state.waiting === 'tick'
                                "
                                class="text-muted-foreground"
                            >
                                Waiting for background work that's already
                                running to finish.
                            </p>
                            <p
                                v-if="
                                    name === 'download' &&
                                    stepStatus(name) === 'current' &&
                                    state.download_size
                                "
                                class="text-muted-foreground"
                            >
                                Downloaded
                                {{ megabytes(state.downloaded ?? 0) }} of
                                {{ megabytes(state.download_size) }} MB.
                            </p>
                            <p
                                v-if="
                                    name === 'download' &&
                                    stepStatus(name) === 'current' &&
                                    state.waiting === 'download'
                                "
                                class="text-muted-foreground"
                            >
                                The download was interrupted, so StarSystem is
                                trying again.
                            </p>
                        </div>
                    </li>
                </ul>

                <Alert
                    v-if="state.mode === 'rollback' && state.error"
                    variant="destructive"
                >
                    <AlertTriangle />
                    <AlertTitle>
                        A step failed, so the previous version is being put back
                    </AlertTitle>
                    <AlertDescription>
                        <p class="font-mono text-xs break-all">
                            {{ state.error }}
                        </p>
                    </AlertDescription>
                </Alert>

                <Alert v-if="state.status === 'stalled'" variant="destructive">
                    <AlertTriangle />
                    <AlertTitle
                        >Putting the previous version back stopped</AlertTitle
                    >
                    <AlertDescription>
                        <p>
                            The site stays in maintenance mode until this
                            finishes. If trying again doesn't help, send this
                            message to your host's support desk:
                        </p>
                        <p class="font-mono text-xs break-all">
                            {{ state.rollback_error }}
                        </p>
                    </AlertDescription>
                </Alert>

                <Alert v-if="lostContact" variant="destructive">
                    <AlertTriangle />
                    <AlertTitle>The server stopped answering</AlertTitle>
                    <AlertDescription>
                        Nothing is lost. Trying again carries on from the last
                        step that finished.
                    </AlertDescription>
                </Alert>

                <Button
                    v-if="state.status === 'stalled' || lostContact"
                    class="self-start"
                    :disabled="http.processing"
                    @click="tryAgain"
                >
                    <Spinner v-if="http.processing" />
                    Try again
                </Button>
            </CardContent>
        </Card>

        <Card v-else>
            <CardHeader>
                <CardTitle>StarSystem {{ current }}</CardTitle>
                <CardDescription>
                    <template v-if="latest.error">{{ latest.error }}</template>
                    <template v-else-if="available && latest.release">
                        Version {{ latest.release.version }} is
                        available<template v-if="latest.release.published_at">
                            (released
                            {{
                                formatTime(latest.release.published_at)
                            }})</template
                        >.
                    </template>
                    <template v-else>This is the latest version.</template>
                    <template v-if="latest.checkedAt">
                        Checked {{ formatTime(latest.checkedAt) }}.
                    </template>
                </CardDescription>
                <a
                    v-if="available && latest.release?.notes_url"
                    :href="latest.release.notes_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="justify-self-start text-sm underline underline-offset-4"
                    data-test="release-notes"
                >
                    Release notes for {{ latest.release.version }}
                </a>
            </CardHeader>
            <CardContent class="flex flex-col gap-4">
                <Alert v-if="latest.warning" data-test="feed-warning">
                    <AlertTriangle />
                    <AlertTitle>The update feed looks out of date</AlertTitle>
                    <AlertDescription>{{ latest.warning }}</AlertDescription>
                </Alert>
                <Alert v-if="incompatible.length" data-test="incompatible">
                    <AlertTriangle />
                    <AlertTitle>
                        Not everything here accepts version
                        {{ latest.release?.version }}
                    </AlertTitle>
                    <AlertDescription>
                        <ul class="grid gap-3">
                            <li
                                v-for="item in incompatible"
                                :key="`${item.kind}/${item.folder}`"
                            >
                                <span class="font-medium text-foreground">
                                    {{ item.name }} {{ item.version }}
                                </span>
                                ({{ item.kind }} in the
                                {{ item.folder }} folder, accepts
                                {{ item.requires }}).
                                {{ item.effect }}
                            </li>
                        </ul>
                    </AlertDescription>
                </Alert>
                <Alert
                    v-if="available && updatesWithComposer"
                    data-test="composer-modules"
                >
                    <AlertTriangle />
                    <AlertTitle>Update StarSystem with Composer</AlertTitle>
                    <AlertDescription>
                        <p>
                            This page can't update StarSystem, because Composer
                            installed these modules and an update from here
                            would replace the libraries they share with it.
                        </p>
                        <ul>
                            <li
                                v-for="(name, packageName) in composerModules"
                                :key="packageName"
                            >
                                <span class="font-medium text-foreground">
                                    {{ name }}
                                </span>
                                <span class="font-mono text-xs break-all">
                                    {{ packageName }}
                                </span>
                            </li>
                        </ul>
                        <p>
                            Update StarSystem with Composer, where you added
                            them. To update from this page instead, remove them
                            with Composer first.
                        </p>
                    </AlertDescription>
                </Alert>
                <template v-if="available && !updatesWithComposer">
                    <p class="text-sm text-muted-foreground">
                        Download a copy of your database below, or export it
                        from your host's control panel, before updating. If a
                        step fails, StarSystem puts the current version's files
                        back by itself. An update never undoes database changes,
                        so that copy is the way back if the data itself is
                        wrong.
                    </p>
                    <div class="grid gap-2">
                        <Label class="flex items-center gap-2 font-normal">
                            <Checkbox
                                v-model="startForm.exported"
                                data-test="database-exported"
                            />
                            I have a copy of the database
                        </Label>
                        <InputError :message="startForm.errors.exported" />
                    </div>
                </template>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="
                            available && latest.release && !updatesWithComposer
                        "
                        data-test="start-update"
                        :disabled="!startForm.exported || startForm.processing"
                        @click="startUpdate"
                    >
                        <Spinner v-if="startForm.processing" />
                        Update to {{ latest.release.version }}
                    </Button>
                    <Button
                        variant="outline"
                        :disabled="checkForm.processing"
                        @click="checkForm.post(check.url())"
                    >
                        <Spinner v-if="checkForm.processing" />
                        Check again
                    </Button>
                </div>
                <InputError
                    :message="
                        (startForm.errors as Record<string, string>).version
                    "
                />
            </CardContent>
        </Card>

        <DatabaseCopyCard v-if="!active" />
    </PageBody>
</template>
