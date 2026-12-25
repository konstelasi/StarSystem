<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { AlertTriangle } from '@lucide/vue';
import { computed } from 'vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useAbilities } from '@/composables/useAbilities';
import { agoText } from '@/lib/agoText';
import { health } from '@/routes/admin';

type BackgroundWork = { minutesSinceLast: number | null };

/**
 * Tells everyone signed in that background work is late, so a field stuck
 * at "Indexing" has an explanation. The Health page explains it in full,
 * so the banner stays off there.
 */
const page = usePage();
const late = computed(
    () => page.props.backgroundWork as BackgroundWork | null | undefined,
);
const onHealth = computed(() => page.component === 'admin/Health');
const { can } = useAbilities();
</script>

<template>
    <div v-if="late && !onHealth" class="px-4 pt-4">
        <Alert variant="destructive">
            <AlertTriangle />
            <AlertTitle>Background work isn't running</AlertTitle>
            <AlertDescription>
                <p>
                    <template v-if="late.minutesSinceLast === null">
                        Nothing has started it on a schedule yet.
                    </template>
                    <template v-else>
                        It was last started on schedule
                        {{ agoText(late.minutesSinceLast) }}.
                    </template>
                    Until it runs, new fields stay at Indexing, and imports and
                    exports don't finish.
                </p>
                <Link
                    v-if="can('health.view')"
                    :href="health()"
                    class="underline underline-offset-4"
                >
                    See how to fix it
                </Link>
                <p v-else>Tell the person who looks after this site.</p>
            </AlertDescription>
        </Alert>
    </div>
</template>
