<script setup lang="ts">
import { History } from '@lucide/vue';
import { computed } from 'vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';

/**
 * Says that an earlier visit left text nobody saved, and asks what to do with
 * it. Putting it back fills the form and saves nothing.
 */
const props = defineProps<{
    /** When the text was kept, in milliseconds. */
    at: number;
    /** Whether the entry was saved after that. */
    savedSince: boolean;
    /** The labels of the fields that putting the text back replaces. */
    labels?: string[];
    /** Whether older text waits to be asked about after this. */
    more?: boolean;
    disabled?: boolean;
}>();

const emit = defineEmits<{ putBack: []; discard: [] }>();

const several = computed(() => (props.labels?.length ?? 0) > 1);
const named = computed(() =>
    new Intl.ListFormat('en').format(props.labels ?? []),
);

const when = computed(() =>
    new Date(props.at).toLocaleString(undefined, {
        day: 'numeric',
        month: 'long',
        hour: '2-digit',
        minute: '2-digit',
    }),
);
</script>

<template>
    <Alert class="max-w-2xl" data-test="kept-text">
        <History />
        <AlertTitle class="line-clamp-none">
            You have text here that wasn't saved
        </AlertTitle>
        <AlertDescription>
            <p>
                It is from {{ when }}, and was kept in this browser.
                <template v-if="savedSince">
                    The entry has been saved since then. Putting this back
                    replaces what {{ named }}
                    {{ several ? 'hold' : 'holds' }} now, so look
                    {{ several ? 'them' : 'it' }} over before you save.
                </template>
                <template v-if="more">
                    There is older unsaved text too, and you will be asked about
                    it next.
                </template>
            </p>
            <div class="flex flex-wrap gap-2 pt-2">
                <Button size="sm" :disabled="disabled" @click="emit('putBack')">
                    Put it back
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="disabled"
                    @click="emit('discard')"
                >
                    Throw it away
                </Button>
            </div>
        </AlertDescription>
    </Alert>
</template>
