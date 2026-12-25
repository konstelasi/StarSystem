<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import InstallLayout from '@/layouts/InstallLayout.vue';

defineOptions({ layout: InstallLayout });

const props = defineProps<{
    cron: string;
    tickUrl: string;
    loginUrl: string;
    email: string;
}>();

const copied = ref<string | null>(null);

// Hosting panels mostly ask for the time and the command in separate boxes,
// where the five stars of a cron line would be an error.
const command = computed(() => props.cron.replace(/^(\S+\s+){5}/, ''));

const copy = async (key: string, text: string) => {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => (copied.value = null), 2000);
    } catch {
        // Some browsers refuse clipboard access; the text stays selectable.
    }
};
</script>

<template>
    <Head title="Installed" />

    <div class="flex flex-col gap-6">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight">
                StarSystem is installed
            </h1>
            <p class="text-sm text-muted-foreground">
                One last thing. StarSystem does some work between visits, such
                as getting new fields ready for filtering, finishing imports and
                clearing out old trash. This is called background work, and your
                host has to start it once a minute.
            </p>
        </header>

        <section class="grid gap-2 text-sm">
            <h2 class="font-medium">Add a cron job (recommended)</h2>
            <p class="text-muted-foreground">
                In your hosting control panel, open "Cron Jobs" (some call it
                "Scheduled tasks"). A cron job is a command your host runs on a
                timer. Choose once per minute, paste this into the command box
                and save.
            </p>
            <div class="flex items-start gap-2">
                <code
                    class="min-w-0 flex-1 rounded-md bg-muted px-3 py-2 font-mono text-xs break-all"
                    data-test="cron"
                    >{{ command }}</code
                >
                <Button
                    variant="outline"
                    size="icon"
                    :aria-label="copied === 'cron' ? 'Copied' : 'Copy'"
                    @click="copy('cron', command)"
                >
                    <Check v-if="copied === 'cron'" />
                    <Copy v-else />
                </Button>
            </div>
            <p class="text-muted-foreground">
                If your panel wants the time and the command as one line, put
                <code>* * * * *</code> and a space in front of it. If the work
                still doesn't start, your host may need the full path to PHP in
                place of the word <code>php</code>, such as
                <code>/usr/local/bin/php</code>.
            </p>
        </section>

        <section class="grid gap-2 text-sm">
            <h2 class="font-medium">No cron jobs on your plan?</h2>
            <p class="text-muted-foreground">
                Use a free website-monitoring or URL-fetch service to open this
                address once a minute instead. Keep it private: anyone with it
                can make your site do background work.
            </p>
            <div class="flex items-start gap-2">
                <code
                    class="min-w-0 flex-1 rounded-md bg-muted px-3 py-2 font-mono text-xs break-all"
                    data-test="tick-url"
                    >{{ tickUrl }}</code
                >
                <Button
                    variant="outline"
                    size="icon"
                    :aria-label="copied === 'tick' ? 'Copied' : 'Copy'"
                    @click="copy('tick', tickUrl)"
                >
                    <Check v-if="copied === 'tick'" />
                    <Copy v-else />
                </Button>
            </div>
        </section>

        <section class="grid gap-1 text-sm">
            <h2 class="font-medium">Email is not set up yet</h2>
            <p class="text-muted-foreground">
                Invitations and password resets can't be emailed until it is.
                After you sign in, set it up on the Mail page.
            </p>
        </section>

        <p class="text-sm text-muted-foreground">
            This page isn't shown again. The Health page tells you whether
            background work is running and shows both of these again.
        </p>

        <Button as-child class="w-full">
            <a :href="loginUrl">Log in as {{ email }}</a>
        </Button>
    </div>
</template>
