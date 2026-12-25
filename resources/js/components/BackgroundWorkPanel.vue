<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, PauseCircle, Server } from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import RunBackgroundWorkController from '@/actions/App/Http/Controllers/Admin/RunBackgroundWorkController';
import TickSecretController from '@/actions/App/Http/Controllers/Admin/TickSecretController';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { agoText } from '@/lib/agoText';

const props = defineProps<{
    /** False where programs that stay running do the work. */
    expected: boolean;
    stale: boolean;
    /** Since the schedule last started it, null when it never has. */
    minutesSinceLast: number | null;
    lastRun: {
        trigger: string;
        startedAt: string;
        error: string | null;
    } | null;
    paused: { since: string | null } | null;
    /** Null for anyone but the install owner. */
    schedule: { cron: string; tickUrl: string | null } | null;
}>();

const state = computed(() => {
    if (props.paused) {
        return 'paused';
    }

    if (!props.expected) {
        return 'server';
    }

    if (props.stale) {
        return 'late';
    }

    return props.lastRun?.error ? 'failing' : 'working';
});

// Hosting panels mostly ask for the time and the command in separate boxes,
// where the five stars of a cron line would be an error.
const command = computed(
    () => props.schedule?.cron.replace(/^(\S+\s+){5}/, '') ?? '',
);

const formatTime = (iso: string) => new Date(iso).toLocaleString();

const running = ref(false);

function run() {
    router.post(
        RunBackgroundWorkController().url,
        {},
        {
            preserveScroll: true,
            onStart: () => (running.value = true),
            onFinish: () => (running.value = false),
        },
    );
}

async function copy(text: string) {
    try {
        await navigator.clipboard.writeText(text);
        toast.success('Copied.');
    } catch {
        toast.error('Your browser blocked copying. Select the text instead.');
    }
}

const confirming = ref(false);

function renew() {
    confirming.value = false;
    router.post(TickSecretController().url, {}, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>Background work</CardTitle>
            <CardDescription class="max-w-3xl">
                Background work is what StarSystem does between visits, such as
                getting new fields ready for filtering, tidying entries after a
                field is renamed or removed, running imports and exports, and
                clearing out old trash and old records.
            </CardDescription>
        </CardHeader>
        <CardContent class="grid gap-4 text-sm">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex min-w-0 items-start gap-2" role="status">
                    <CheckCircle2
                        v-if="state === 'working'"
                        class="mt-0.5 size-4 shrink-0 text-success"
                    />
                    <PauseCircle
                        v-else-if="state === 'paused'"
                        class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                    />
                    <Server
                        v-else-if="state === 'server'"
                        class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                    />
                    <AlertTriangle
                        v-else
                        class="mt-0.5 size-4 shrink-0 text-destructive"
                    />

                    <p v-if="state === 'paused'">
                        <strong class="font-medium">Paused.</strong>
                        StarSystem is updating itself<template
                            v-if="paused?.since"
                        >
                            (since {{ formatTime(paused.since) }})</template
                        >. The work carries on by itself when the update
                        finishes.
                    </p>
                    <p v-else-if="state === 'server'">
                        This server keeps programs running that do this work, so
                        there is nothing to schedule.
                    </p>
                    <p v-else-if="state === 'working'">
                        <strong class="font-medium">Working.</strong>
                        It last ran {{ agoText(minutesSinceLast ?? 0) }}. There
                        is nothing you need to do.
                    </p>
                    <p v-else-if="state === 'failing' && !schedule">
                        <strong class="font-medium"
                            >The last run failed.</strong
                        >
                        Ask whoever installed StarSystem to look into it. They
                        can see the reason on this page.
                    </p>
                    <p v-else-if="state === 'failing'">
                        <strong class="font-medium"
                            >The last run failed.</strong
                        >
                        Its message is in the list of recent runs. Check that
                        the folders on this page are marked as fine, then ask
                        your host whether the database is working and send them
                        that message.
                    </p>
                    <p v-else>
                        <strong class="font-medium">Not running.</strong>
                        <template v-if="minutesSinceLast === null">
                            Nothing has started it on a schedule yet.
                        </template>
                        <template v-else>
                            The schedule last started it
                            {{ agoText(minutesSinceLast) }}, and it should do so
                            every minute.
                        </template>
                        New fields stay at Indexing, and imports and exports
                        don't finish.
                        <template v-if="lastRun?.trigger === 'manual'">
                            The run started by hand at
                            {{ formatTime(lastRun.startedAt) }} doesn't count as
                            a schedule.
                        </template>
                    </p>
                </div>

                <div v-if="schedule && expected && !paused" class="shrink-0">
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="running"
                        @click="run"
                    >
                        {{ running ? 'Running…' : 'Run it now' }}
                    </Button>
                </div>
            </div>

            <p v-if="!schedule && state === 'late'">
                Ask the person who installed StarSystem to fix this. The steps
                are shown to them on this page.
            </p>

            <component
                :is="state === 'late' ? 'div' : 'details'"
                v-if="schedule && expected"
            >
                <summary
                    v-if="state !== 'late'"
                    class="cursor-pointer text-muted-foreground"
                >
                    How it is started, for moving or setting up again
                </summary>

                <h3 v-if="state === 'late'" class="font-medium">What to do</h3>

                <ol class="mt-2 grid list-decimal gap-2 pl-5">
                    <li>
                        Sign in to your hosting control panel and open "Cron
                        Jobs" (some call it "Scheduled tasks"). A cron job is a
                        command your host runs for you on a timer.
                    </li>
                    <li>
                        Choose once per minute. If your plan doesn't allow that,
                        pick the shortest time it offers.
                    </li>
                    <li>
                        Paste this into the command box and save.
                        <div class="mt-1 flex items-start gap-2">
                            <code
                                class="min-w-0 rounded-md bg-muted px-3 py-2 font-mono text-xs break-all"
                                >{{ command }}</code
                            >
                            <Button
                                size="sm"
                                variant="outline"
                                @click="copy(command)"
                            >
                                Copy
                            </Button>
                        </div>
                        <p class="mt-1 text-muted-foreground">
                            If your panel wants the time and the command as one
                            line, put <code>* * * * *</code> and a space in
                            front of it.
                        </p>
                    </li>
                    <li>
                        Wait a few minutes and reload this page. If it still
                        says it isn't running, your host may need the full path
                        to PHP in place of the word <code>php</code>, such as
                        <code>/usr/local/bin/php</code>. Their support can tell
                        you the path.
                    </li>
                </ol>

                <div class="mt-4 grid gap-2">
                    <p>
                        No cron jobs on your plan? Use a service that opens a
                        web address on a timer and give it this one, every
                        minute if it can. Keep the address private.
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        <code
                            v-if="schedule.tickUrl"
                            class="min-w-0 rounded-md bg-muted px-3 py-2 font-mono text-xs break-all"
                            >{{ schedule.tickUrl }}</code
                        >
                        <span v-else class="text-muted-foreground">
                            The secret address is off.
                        </span>
                        <Button
                            v-if="schedule.tickUrl"
                            size="sm"
                            variant="outline"
                            @click="copy(schedule.tickUrl)"
                        >
                            Copy
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            @click="
                                schedule.tickUrl ? (confirming = true) : renew()
                            "
                        >
                            {{
                                schedule.tickUrl
                                    ? 'Renew the secret'
                                    : 'Turn it on'
                            }}
                        </Button>
                    </div>
                </div>
            </component>
        </CardContent>
    </Card>

    <Dialog v-model:open="confirming">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Renew the secret address?</DialogTitle>
                <DialogDescription>
                    The old address stops working at once, so the job at your
                    host has to be changed to the new one.
                </DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button variant="outline" @click="confirming = false">
                    Cancel
                </Button>
                <Button @click="renew">Renew it</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
