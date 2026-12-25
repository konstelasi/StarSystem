<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { AlertTriangle, Puzzle, Upload } from '@lucide/vue';
import ModuleController from '@/actions/App/Http/Controllers/Admin/ModuleController';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
import { Label } from '@/components/ui/label';
import { show as guide } from '@/routes/admin/guides';
import { create, index } from '@/routes/admin/modules';

type ModuleRow = {
    slug: string | null;
    name: string;
    version: string | null;
    installedVersion: string | null;
    description: string;
    author: string;
    requires: string | null;
    bundled: boolean;
    package: string | null;
    enabled: boolean;
    updatePending: boolean;
    problem: string | null;
    notices: string[];
    lastError: string | null;
    lastErrorAt: string | null;
};

defineProps<{
    modules: ModuleRow[];
    safeMode: 'env' | 'file' | null;
    safeModeAll: boolean;
    coreVersion: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Modules', href: index() }],
    },
});

const formatTime = (iso: string) => new Date(iso).toLocaleString();
</script>

<template>
    <Head title="Modules" />

    <PageBody>
        <PageHeader
            title="Modules"
            :description="`Modules add features to StarSystem ${coreVersion}. They run for every site on this install.`"
        >
            <template #actions>
                <Button as-child>
                    <Link :href="create()">
                        <Upload />
                        Upload module
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <p class="text-sm">
            <Link :href="guide('modules')" class="underline underline-offset-4">
                Read the guide
            </Link>
            to writing one of your own.
        </p>

        <Alert v-if="safeMode">
            <AlertTriangle />
            <AlertTitle>Safe mode is on</AlertTitle>
            <AlertDescription>
                <p v-if="safeModeAll">
                    No module is loaded, whatever it says below. You can still
                    disable or uninstall the module that caused trouble.
                </p>
                <p v-else>
                    Only the modules that ship with StarSystem are loaded,
                    whatever it says below. You can still disable or uninstall
                    the module that caused trouble. If a shipped module is the
                    fault,
                    <template v-if="safeMode === 'file'">
                        write <code>all</code> into the
                        <code>safe-mode</code> file.
                    </template>
                    <template v-else>
                        set <code>STARSYSTEM_SAFE_MODE=all</code>.
                    </template>
                </p>
                <p v-if="safeMode === 'file'">
                    Turn safe mode off by deleting the
                    <code>safe-mode</code> file in the storage folder.
                </p>
                <p v-else>
                    Turn safe mode off by setting
                    <code>STARSYSTEM_SAFE_MODE=false</code> in
                    <code>.env</code>.
                </p>
            </AlertDescription>
        </Alert>

        <Card v-if="modules.length === 0">
            <CardHeader class="items-center text-center">
                <Puzzle class="size-8 text-muted-foreground" />
                <CardTitle>No modules yet</CardTitle>
                <CardDescription>
                    Upload a module as a zip, or copy its folder into
                    <code>modules/</code> over FTP. A module can also be
                    installed with Composer.
                </CardDescription>
            </CardHeader>
        </Card>

        <div v-else class="grid gap-4 lg:grid-cols-2">
            <Card
                v-for="module in modules"
                :key="module.slug ?? module.name"
                :data-test="`module-${module.slug ?? module.name}`"
            >
                <CardHeader>
                    <div class="flex flex-wrap items-center gap-2">
                        <CardTitle>{{ module.name }}</CardTitle>
                        <span
                            v-if="module.version"
                            class="text-sm text-muted-foreground tabular-nums"
                        >
                            {{ module.version }}
                        </span>
                        <Badge v-if="module.enabled">Enabled</Badge>
                        <Badge v-else variant="outline">Disabled</Badge>
                        <Badge v-if="module.bundled" variant="outline">
                            Part of StarSystem
                        </Badge>
                        <Badge v-if="module.updatePending" variant="secondary">
                            Update ready
                        </Badge>
                        <Badge
                            v-if="module.problem || module.lastError"
                            variant="destructive"
                        >
                            Needs attention
                        </Badge>
                    </div>
                    <CardDescription v-if="module.description">
                        {{ module.description }}
                    </CardDescription>
                    <p
                        v-for="notice in module.notices"
                        :key="notice"
                        class="text-sm break-words text-muted-foreground"
                    >
                        {{ notice }}
                    </p>
                </CardHeader>

                <CardContent class="grid gap-3 text-sm">
                    <dl
                        v-if="
                            module.author || module.requires || module.package
                        "
                        class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1"
                    >
                        <template v-if="module.author">
                            <dt class="text-muted-foreground">Author</dt>
                            <dd>{{ module.author }}</dd>
                        </template>
                        <template v-if="module.requires">
                            <dt class="text-muted-foreground">Needs</dt>
                            <dd>StarSystem {{ module.requires }}</dd>
                        </template>
                        <template v-if="module.package">
                            <dt class="text-muted-foreground">Package</dt>
                            <dd class="break-all">
                                {{ module.package }}, updated and removed with
                                Composer
                            </dd>
                        </template>
                        <template v-if="module.updatePending">
                            <dt class="text-muted-foreground">Database</dt>
                            <dd>
                                At {{ module.installedVersion }}, files at
                                {{ module.version }}
                            </dd>
                        </template>
                    </dl>

                    <p v-if="module.problem" class="text-destructive">
                        {{ module.problem }}
                    </p>

                    <div
                        v-if="module.lastError"
                        class="grid gap-2 rounded-md border border-destructive/30 bg-destructive/5 p-3"
                    >
                        <p class="font-medium text-destructive">
                            {{
                                module.enabled
                                    ? 'Last error, and the module is still on'
                                    : 'Switched off after an error'
                            }}<template v-if="module.lastErrorAt">
                                on
                                {{ formatTime(module.lastErrorAt) }}</template
                            >
                        </p>
                        <p class="font-mono text-xs break-all">
                            {{ module.lastError }}
                        </p>
                        <Form
                            v-if="module.slug"
                            v-bind="ModuleController.dismiss.form(module.slug)"
                            :options="{ preserveScroll: true }"
                        >
                            <Button
                                type="submit"
                                variant="ghost"
                                size="sm"
                                :aria-label="`Dismiss the error of ${module.name}`"
                            >
                                Dismiss
                            </Button>
                        </Form>
                    </div>
                </CardContent>

                <CardFooter v-if="module.slug" class="flex flex-wrap gap-2">
                    <Form
                        v-if="module.enabled"
                        v-bind="ModuleController.disable.form(module.slug)"
                        :options="{ preserveScroll: true }"
                        v-slot="{ processing }"
                    >
                        <Button
                            type="submit"
                            variant="secondary"
                            :disabled="processing"
                            :aria-label="`Disable ${module.name}`"
                        >
                            Disable
                        </Button>
                    </Form>
                    <Form
                        v-else-if="module.version && !module.problem"
                        v-bind="ModuleController.enable.form(module.slug)"
                        :options="{ preserveScroll: true }"
                        v-slot="{ processing }"
                    >
                        <Button
                            type="submit"
                            :disabled="processing"
                            :aria-label="`Enable ${module.name}`"
                        >
                            Enable
                        </Button>
                    </Form>

                    <Form
                        v-if="module.updatePending"
                        v-bind="ModuleController.update.form(module.slug)"
                        :options="{ preserveScroll: true }"
                        v-slot="{ processing }"
                    >
                        <Button
                            type="submit"
                            :disabled="processing"
                            :aria-label="`Apply update of ${module.name}`"
                        >
                            Apply update
                        </Button>
                    </Form>

                    <!-- A running module is disabled first. In safe mode, or
                         after an error, it may show as enabled and not be
                         running. -->
                    <Dialog
                        v-if="
                            !module.bundled &&
                            !module.package &&
                            (!module.enabled ||
                                module.problem ||
                                module.lastError ||
                                safeMode)
                        "
                    >
                        <DialogTrigger as-child>
                            <Button
                                variant="destructive"
                                class="ml-auto"
                                :aria-label="`Uninstall ${module.name}`"
                            >
                                Uninstall
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <Form
                                v-bind="
                                    ModuleController.destroy.form(module.slug)
                                "
                                class="space-y-6"
                                v-slot="{ processing }"
                            >
                                <DialogHeader class="space-y-3">
                                    <DialogTitle>
                                        Uninstall {{ module.name }}?
                                    </DialogTitle>
                                    <DialogDescription>
                                        Its files are deleted from
                                        <code>modules/</code>. This can't be
                                        undone, but you can upload the module
                                        again later.
                                    </DialogDescription>
                                </DialogHeader>

                                <Label class="flex items-start gap-3">
                                    <Checkbox name="delete_data" />
                                    <span class="grid gap-1">
                                        <span>Delete its data too</span>
                                        <span
                                            class="text-sm font-normal text-muted-foreground"
                                        >
                                            Removes the tables it created, for
                                            every site. Left unticked, they stay
                                            for when you add the module again.
                                        </span>
                                    </span>
                                </Label>

                                <DialogFooter class="gap-2">
                                    <DialogClose as-child>
                                        <Button variant="secondary">
                                            Cancel
                                        </Button>
                                    </DialogClose>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        :disabled="processing"
                                    >
                                        Uninstall
                                    </Button>
                                </DialogFooter>
                            </Form>
                        </DialogContent>
                    </Dialog>
                </CardFooter>
            </Card>
        </div>
    </PageBody>
</template>
