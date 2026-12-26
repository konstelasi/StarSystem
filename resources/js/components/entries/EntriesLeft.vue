<script setup lang="ts">
/**
 * The entries that publishing several at once left as they were, by name, with
 * the reason for each.
 */
import { Link } from '@inertiajs/vue3';
import { onMounted, useTemplateRef, watch } from 'vue';
import { Button } from '@/components/ui/button';
import type { LeftEntries } from '@/types/entries';

const props = defineProps<{ left: LeftEntries }>();

const emit = defineEmits<{ close: [] }>();

const box = useTemplateRef('box');

// The bar that started the action is gone by now, so focus would be nowhere.
const takeFocus = () => box.value?.focus();

onMounted(takeFocus);
watch(() => props.left, takeFocus, { flush: 'post' });
</script>

<template>
    <section
        ref="box"
        tabindex="-1"
        aria-labelledby="entries-left-title"
        class="space-y-2 rounded-lg border px-4 py-3 text-sm"
    >
        <div class="flex items-center justify-between gap-3">
            <h2 id="entries-left-title" class="font-medium">
                {{ left.title }}
            </h2>
            <Button size="sm" variant="ghost" @click="emit('close')">
                Close
            </Button>
        </div>
        <ul class="space-y-1">
            <li v-for="entry in left.entries" :key="entry.id">
                <Link
                    v-if="entry.url"
                    :href="entry.url"
                    class="font-medium underline underline-offset-4"
                >
                    {{ entry.name }}
                </Link>
                <span v-else class="font-medium">{{ entry.name }}</span>
                <span class="block text-muted-foreground">
                    {{ entry.reason }}
                </span>
            </li>
        </ul>
    </section>
</template>
