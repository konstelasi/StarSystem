<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import ReleaseNoticeController from '@/actions/App/Http/Controllers/Admin/ReleaseNoticeController';
import { useAbilities } from '@/composables/useAbilities';
import { updates } from '@/routes/admin';

/**
 * One quiet line for the install owner when a newer release is out. Closing
 * it hides that version in this browser only.
 */
const DISMISSED = 'starsystem.release-notice';

const page = usePage();
const { installOwner } = useAbilities();
const version = ref<string | null>(null);
const onUpdates = computed(() => page.component === 'admin/Updates');

onMounted(async () => {
    if (!installOwner.value) {
        return;
    }

    try {
        const response = await fetch(ReleaseNoticeController().url, {
            headers: { Accept: 'application/json' },
        });

        if (response.ok) {
            const found = (await response.json()).version as string | null;

            if (found !== localStorage.getItem(DISMISSED)) {
                version.value = found;
            }
        }
    } catch {
        // No banner is the right answer when the check can't be made.
    }
});

function dismiss() {
    localStorage.setItem(DISMISSED, version.value ?? '');
    version.value = null;
}
</script>

<template>
    <div
        v-if="version && !onUpdates"
        class="mx-4 mt-4 flex items-center justify-between gap-3 rounded-lg border px-4 py-2 text-sm"
    >
        <p>
            StarSystem {{ version }} is out.
            <Link :href="updates()" class="underline underline-offset-4">
                See Updates
            </Link>
        </p>
        <button
            type="button"
            class="text-muted-foreground"
            aria-label="Hide this notice"
            @click="dismiss"
        >
            <X class="size-4" />
        </button>
    </div>
</template>
