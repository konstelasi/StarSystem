<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { show } from '@/routes/admin/keys';
import type { KnownKeys } from '@/types/keys';

/**
 * Says which API keys go on working after somebody is paused or removed,
 * since they may still know a secret.
 */
const props = defineProps<{ keys: KnownKeys; who: string }>();

const count = computed(() =>
    props.keys.count === 1
        ? '1 working API key'
        : `${props.keys.count} working API keys`,
);
</script>

<template>
    <div class="grid gap-2 rounded-md border px-3 py-2.5 text-sm">
        <p>
            {{ who }} made or was shown {{ count }}. Apps can go on using
            {{ keys.count === 1 ? 'it' : 'them' }}, and so can anyone who kept
            the secret.
            <template v-if="keys.list.length === 0">
                Ask someone who manages API keys to look at
                {{ keys.count === 1 ? 'it' : 'them' }}.
            </template>
        </p>
        <ul v-if="keys.list.length > 0" class="flex flex-wrap gap-x-4 gap-y-1">
            <li v-for="key in keys.list" :key="key.id">
                <Link
                    :href="show(key.id)"
                    class="font-medium underline underline-offset-4"
                    >{{ key.name }}</Link
                >
            </li>
        </ul>
    </div>
</template>
