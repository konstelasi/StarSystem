<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2 } from '@lucide/vue';
import BackgroundWorkPanel from '@/components/BackgroundWorkPanel.vue';
import KeepingTimeForm from '@/components/KeepingTimeForm.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useAbilities } from '@/composables/useAbilities';
import { health } from '@/routes/admin';
import { show as guide } from '@/routes/admin/guides';
import { trash } from '@/routes/admin/health';

type TickRun = {
    id: number;
    trigger: 'cron' | 'url' | 'manual';
    startedAt: string;
    elapsedSeconds: number | null;
    budgetSeconds: number | null;
    rounds: number | null;
    stopReason: string | null;
    error: string | null;
};

const props = defineProps<{
    profile: 'shared' | 'server';
    tick: {
        expected: boolean;
        staleAfterMinutes: number;
        minutesSinceLast: number | null;
        stale: boolean;
        recent: TickRun[];
    };
    paused: { reason: string; since: string | null } | null;
    server: {
        version: string;
        engine: string | null;
        supported: boolean;
        error: string | null;
    };
    stardust: {
        bootstrapped: boolean;
        sync_queue: number;
        oldest_sync_at: string | null;
        dead_letters: number;
        slots: Record<string, number>;
        imports: Record<string, number>;
        exports: Record<string, number>;
    };
    paths: { name: string; path: string; writable: boolean; public: boolean }[];
    tickUrlEnabled: boolean;
    /** The address a request came through, when it is a proxy nobody named. */
    unnamedProxy: string | null;
    /** Days trashed entries and deleted files are kept. */
    trashDays: number;
    /** Null for anyone but the install owner. */
    schedule: { cron: string; tickUrl: string | null } | null;
}>();

const { installOwner } = useAbilities();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Health', href: health() }],
    },
});

const pending = (counts: Record<string, number>) =>
    (counts.pending ?? 0) + (counts.processing ?? 0);

const stopReasonLabel: Record<string, string> = {
    idle: 'Finished all work',
    budget_spent: 'Time was up, continues next run',
    shutdown: 'Stopped early',
    lock_contended: 'Skipped, another run was already going',
    paused: 'Skipped, paused for an update',
};

const triggerLabel: Record<TickRun['trigger'], string> = {
    cron: 'Schedule',
    url: 'Web address',
    manual: 'By hand',
};

const formatTime = (iso: string) => new Date(iso).toLocaleString();
</script>

<template>
    <Head title="Health" />

    <PageBody>
        <PageHeader
            title="Health"
            description="Whether background work is running, and what this install runs on."
        />

        <p class="text-sm">
            Moving to another host?
            <Link :href="guide('moving')" class="underline underline-offset-4">
                Read the guide
            </Link>
        </p>

        <Alert v-if="!server.supported" variant="destructive">
            <AlertTriangle />
            <AlertTitle
                >Your host's database is too old for StarSystem</AlertTitle
            >
            <AlertDescription>
                {{ server.error }} Ask your host for MySQL 8.0.13 or newer, or
                MariaDB 10.11 or newer.
            </AlertDescription>
        </Alert>

        <Alert v-if="unnamedProxy">
            <AlertTriangle />
            <AlertTitle>Your visitors may all count as one</AlertTitle>
            <AlertDescription>
                This request came through {{ unnamedProxy }}, which passed it on
                for someone else. If that is a proxy of yours, such as
                Cloudflare or a load balancer, name its addresses in
                TRUSTED_PROXIES in the .env file. Until then, everyone who comes
                through it shares the limits on the contact form and the
                sign-in.
            </AlertDescription>
        </Alert>

        <BackgroundWorkPanel
            :expected="tick.expected"
            :stale="tick.stale"
            :minutes-since-last="tick.minutesSinceLast"
            :last-run="tick.recent[0] ?? null"
            :paused="paused"
            :schedule="schedule"
        />

        <div class="grid gap-4 md:grid-cols-3">
            <Card>
                <CardHeader>
                    <CardDescription>
                        Entries being made ready for filters
                    </CardDescription>
                    <CardTitle class="text-2xl tabular-nums">
                        {{ stardust.sync_queue }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="text-sm text-muted-foreground">
                    <template v-if="stardust.oldest_sync_at">
                        Oldest since {{ formatTime(stardust.oldest_sync_at) }}.
                        Shared by all sites.
                    </template>
                    <template v-else>Nothing waiting.</template>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardDescription>
                        Entries missing from filters
                    </CardDescription>
                    <CardTitle
                        class="text-2xl tabular-nums"
                        :class="{
                            'text-destructive': stardust.dead_letters > 0,
                        }"
                    >
                        {{ stardust.dead_letters }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="text-sm text-muted-foreground">
                    They can still be read and edited, but a filter doesn't find
                    them. Counted across all sites.
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardDescription>Imports and exports</CardDescription>
                    <CardTitle class="text-2xl tabular-nums">
                        {{ pending(stardust.imports) }} /
                        {{ pending(stardust.exports) }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="text-sm text-muted-foreground">
                    Imports and exports still running on this site. Background
                    work finishes them.
                </CardContent>
            </Card>
        </div>

        <div class="grid gap-4 lg:grid-cols-3">
            <Card class="lg:col-span-2">
                <CardHeader>
                    <CardTitle>Recent runs</CardTitle>
                    <CardDescription>
                        One run serves every site on this install.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <p
                        v-if="tick.recent.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        No runs yet.
                    </p>
                    <div v-else class="data-table">
                        <table class="w-full text-sm">
                            <thead>
                                <tr>
                                    <th class="py-2 pr-4">Started</th>
                                    <th class="py-2 pr-4 max-sm:hidden">
                                        Started by
                                    </th>
                                    <th class="py-2 pr-4 max-sm:hidden">
                                        Duration
                                    </th>
                                    <th class="py-2">Result</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="run in tick.recent"
                                    :key="run.id"
                                    class="align-top"
                                >
                                    <td class="py-2 pr-4 whitespace-nowrap">
                                        {{ formatTime(run.startedAt) }}
                                    </td>
                                    <td class="py-2 pr-4 max-sm:hidden">
                                        <Badge variant="outline">
                                            {{ triggerLabel[run.trigger] }}
                                        </Badge>
                                    </td>
                                    <td
                                        class="py-2 pr-4 whitespace-nowrap tabular-nums max-sm:hidden"
                                    >
                                        <template
                                            v-if="run.elapsedSeconds !== null"
                                        >
                                            {{ run.elapsedSeconds.toFixed(1) }}s
                                            of {{ run.budgetSeconds }}s
                                        </template>
                                        <span
                                            v-else
                                            class="text-muted-foreground"
                                            >Not recorded</span
                                        >
                                    </td>
                                    <td class="py-2">
                                        <span
                                            v-if="run.error"
                                            class="text-destructive"
                                        >
                                            {{ run.error }}
                                        </span>
                                        <span v-else-if="run.stopReason">
                                            {{
                                                stopReasonLabel[
                                                    run.stopReason
                                                ] ?? run.stopReason
                                            }}
                                        </span>
                                        <span v-else>Running…</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <div class="flex flex-col gap-4">
                <Card>
                    <CardHeader>
                        <CardTitle>Install</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl
                            class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm"
                        >
                            <dt class="text-muted-foreground">Database</dt>
                            <dd>
                                {{ server.engine ?? 'Unsupported' }}
                                {{ server.version }}
                            </dd>
                            <dt class="text-muted-foreground">Setup</dt>
                            <dd>
                                {{
                                    profile === 'shared'
                                        ? 'Shared hosting'
                                        : 'Own server'
                                }}
                            </dd>
                            <dt class="text-muted-foreground">
                                Starting background work by a web address
                            </dt>
                            <dd>{{ tickUrlEnabled ? 'On' : 'Off' }}</dd>
                            <dt class="text-muted-foreground">StarDust</dt>
                            <dd>
                                {{
                                    stardust.bootstrapped
                                        ? 'Installed'
                                        : 'Not set up. Whoever installed this site has to finish the installation.'
                                }}
                            </dd>
                        </dl>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Trash</CardTitle>
                        <CardDescription>
                            Trashed entries and deleted files are removed for
                            good after {{ trashDays }}
                            {{ trashDays === 1 ? 'day' : 'days' }}, on every
                            site.
                        </CardDescription>
                    </CardHeader>
                    <CardContent v-if="installOwner">
                        <KeepingTimeForm
                            id="trash-days"
                            :days="trashDays"
                            :min="1"
                            :url="trash().url"
                        />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Folders</CardTitle>
                        <CardDescription>
                            Must be writable and never served to the web.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <ul class="grid gap-3 text-sm">
                            <li
                                v-for="path in paths"
                                :key="path.name"
                                class="flex items-start gap-2"
                            >
                                <CheckCircle2
                                    v-if="path.writable && !path.public"
                                    class="mt-0.5 size-4 shrink-0 text-success"
                                />
                                <AlertTriangle
                                    v-else
                                    class="mt-0.5 size-4 shrink-0 text-destructive"
                                />
                                <div class="min-w-0">
                                    <div>{{ path.name }}</div>
                                    <div
                                        class="truncate text-xs text-muted-foreground"
                                        :title="path.path"
                                    >
                                        {{ path.path }}
                                    </div>
                                    <div
                                        v-if="!path.writable || path.public"
                                        class="text-xs text-destructive"
                                    >
                                        {{
                                            !path.writable
                                                ? 'Not writable'
                                                : 'Inside the public folder'
                                        }}
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </CardContent>
                </Card>

                <details class="rounded-xl border px-6 py-4 text-sm">
                    <summary class="cursor-pointer font-medium">
                        Details for support
                    </summary>
                    <h2 class="mt-4 font-medium">Index slots</h2>
                    <p class="text-muted-foreground">
                        Capacity shared by every site.
                    </p>
                    <p
                        v-if="Object.keys(stardust.slots).length === 0"
                        class="mt-2 text-muted-foreground"
                    >
                        None yet. StarDust adds them as fields become
                        filterable.
                    </p>
                    <dl v-else class="mt-2 grid grid-cols-[1fr_auto] gap-y-1">
                        <template
                            v-for="(count, status) in stardust.slots"
                            :key="status"
                        >
                            <dt class="text-muted-foreground">{{ status }}</dt>
                            <dd class="tabular-nums">{{ count }}</dd>
                        </template>
                    </dl>
                </details>
            </div>
        </div>
    </PageBody>
</template>
