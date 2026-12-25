<script setup lang="ts">
import { Sparkles } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { askAi, useAiHelp } from '@/lib/ai';
import { picture } from '@/routes/admin/ai/help';
import type { StoredFile } from '@/types/files';

/**
 * Suggests alternative text for a picture. Using it fills the form, which
 * the person still saves.
 */
const props = defineProps<{ file: StoredFile; current: string }>();
const emit = defineEmits<{ accept: [text: string] }>();

/** Same as PictureDescriber::MIMES on the server. */
const MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

const help = useAiHelp();
const available = computed(() => help.value && MIMES.includes(props.file.mime));

const asking = ref(false);
const suggestion = ref('');
const error = ref('');

watch(
    () => props.file.uuid,
    () => {
        suggestion.value = '';
        error.value = '';
        asking.value = false;
    },
);

async function ask() {
    const uuid = props.file.uuid;
    asking.value = true;
    error.value = '';

    try {
        const answer = await askAi<{ text: string }>(picture(uuid).url);

        // Another file may have been opened while this one was described.
        if (uuid === props.file.uuid) {
            suggestion.value = answer.text;
        }
    } catch (e) {
        if (uuid === props.file.uuid) {
            error.value =
                e instanceof Error ? e.message : 'No answer came back.';
        }
    } finally {
        if (uuid === props.file.uuid) {
            asking.value = false;
        }
    }
}

function accept() {
    emit('accept', suggestion.value);
    suggestion.value = '';
}
</script>

<template>
    <div v-if="available" class="grid gap-2">
        <div>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                class="-ml-2 text-muted-foreground"
                title="Sends this picture to the site's AI provider"
                :disabled="asking"
                @click="ask"
            >
                <Spinner v-if="asking" />
                <Sparkles v-else />
                Suggest a description
            </Button>
        </div>
        <InputError :message="error" />
        <div
            v-if="suggestion"
            class="grid gap-2 rounded-md border bg-muted/40 p-3 text-sm"
            aria-live="polite"
        >
            <p class="break-words">{{ suggestion }}</p>
            <div class="flex gap-2">
                <Button type="button" size="sm" @click="accept">
                    {{ current.trim() === '' ? 'Use it' : 'Replace my text' }}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="suggestion = ''"
                >
                    Dismiss
                </Button>
            </div>
        </div>
    </div>
</template>
