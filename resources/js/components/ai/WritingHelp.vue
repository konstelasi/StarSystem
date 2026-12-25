<script setup lang="ts">
import { Sparkles, Undo2, X } from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import { useWritingHelp } from '@/components/ai/writingHelpContext';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { numberSetting } from '@/fields/support';
import { askAi, useAiHelp } from '@/lib/ai';
import { text as textRoute } from '@/routes/admin/ai/help';
import type { FieldSpecJson } from '@/types/schema';

/**
 * Writing help under one text field. The suggestion sits beside the current
 * text and takes its place only when the person accepts it, and even then
 * the entry still has to be saved.
 */
const props = defineProps<{
    field: FieldSpecJson;
    text: string;
    disabled?: boolean;
}>();

const emit = defineEmits<{ accept: [text: string] }>();

/** Shows a text that is HTML the way it will look, for reading only. */
defineSlots<{ preview?: (props: { html: string }) => unknown }>();

type Action = 'draft' | 'shorten' | 'improve' | 'translate';

/** Same as WritingHelp::LONGEST_TEXT on the server. */
const LONGEST_TEXT = 5000;

const context = useWritingHelp();
const available = useAiHelp();
const id = useId();

const open = ref(false);
const request = ref('');
const language = ref('');
const asking = ref<Action | null>(null);
const suggestion = ref<string | null>(null);
const replaced = ref<{ before: string; after: string } | null>(null);
const error = ref('');

const empty = computed(() => props.text.trim() === '');
const tooLong = computed(() => props.text.length > LONGEST_TEXT);
const cannotRewrite = computed(
    () => empty.value || tooLong.value || asking.value !== null,
);

const maxLength = computed(() =>
    props.field.type === 'text'
        ? numberSetting(props.field, 'max_length')
        : null,
);
const overflow = computed(
    () =>
        maxLength.value !== null &&
        (suggestion.value ?? '').length > maxLength.value,
);

/** Offered only while the field still holds what was accepted. */
const canUndo = computed(
    () => replaced.value !== null && replaced.value.after === props.text,
);

async function ask(action: Action) {
    if (context === null) {
        return;
    }

    asking.value = action;
    error.value = '';

    try {
        const { model, inside } = context;
        const answer = await askAi<{ text: string }>(textRoute(model).url, {
            ...(inside === null
                ? { field: props.field.uuid }
                : { ...inside, value: props.field.key }),
            action,
            text: props.text,
            request: action === 'draft' ? request.value : null,
            language: action === 'translate' ? language.value : null,
        });
        suggestion.value = answer.text;
    } catch (e) {
        error.value = e instanceof Error ? e.message : 'No answer came back.';
    } finally {
        asking.value = null;
    }
}

function accept() {
    if (suggestion.value === null) {
        return;
    }

    replaced.value = { before: props.text, after: suggestion.value };
    emit('accept', suggestion.value);
    suggestion.value = null;
    open.value = false;
}

function undo() {
    if (replaced.value !== null) {
        emit('accept', replaced.value.before);
        replaced.value = null;
    }
}
</script>

<template>
    <div v-if="available && context !== null && !disabled" class="grid gap-2">
        <div v-if="!open" class="flex flex-wrap items-center gap-1">
            <Button
                type="button"
                variant="ghost"
                size="sm"
                class="-ml-2 text-muted-foreground"
                :aria-label="`Help with writing ${field.label}`"
                @click="open = true"
            >
                <Sparkles /> Help me write
            </Button>
            <Button
                v-if="canUndo"
                type="button"
                variant="ghost"
                size="sm"
                @click="undo"
            >
                <Undo2 /> Put my text back
            </Button>
        </div>

        <section
            v-else
            class="grid gap-3 rounded-md border bg-muted/40 p-3 text-sm"
            :aria-label="`Help with writing ${field.label}`"
        >
            <div class="flex items-start justify-between gap-2">
                <p class="text-muted-foreground">
                    This field's text is sent to the site's AI provider. Nothing
                    changes until you use the suggestion.
                </p>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    aria-label="Close writing help"
                    @click="open = false"
                >
                    <X />
                </Button>
            </div>

            <div class="grid gap-1.5">
                <Label :for="`${id}-request`">Write something new</Label>
                <div class="flex gap-2">
                    <Input
                        :id="`${id}-request`"
                        v-model="request"
                        maxlength="1000"
                        placeholder="Two sentences about our new opening hours"
                        @keydown.enter.prevent="
                            request.trim() !== '' && !asking && ask('draft')
                        "
                    />
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="
                            request.trim() === '' || tooLong || asking !== null
                        "
                        @click="ask('draft')"
                    >
                        <Spinner v-if="asking === 'draft'" />
                        Draft
                    </Button>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="cannotRewrite"
                    @click="ask('shorten')"
                >
                    <Spinner v-if="asking === 'shorten'" />
                    Shorten
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="cannotRewrite"
                    @click="ask('improve')"
                >
                    <Spinner v-if="asking === 'improve'" />
                    Improve
                </Button>
                <span class="flex items-center gap-2">
                    <Label :for="`${id}-language`" class="sr-only"
                        >Language to translate to</Label
                    >
                    <Input
                        :id="`${id}-language`"
                        v-model="language"
                        class="h-8 w-36"
                        maxlength="40"
                        placeholder="Indonesian"
                        @keydown.enter.prevent="
                            language.trim() !== '' &&
                            !cannotRewrite &&
                            ask('translate')
                        "
                    />
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="cannotRewrite || language.trim() === ''"
                        @click="ask('translate')"
                    >
                        <Spinner v-if="asking === 'translate'" />
                        Translate
                    </Button>
                </span>
            </div>

            <p v-if="tooLong" class="text-muted-foreground">
                This text has {{ text.length.toLocaleString() }} characters, and
                writing help takes at most {{ LONGEST_TEXT.toLocaleString() }}.
            </p>
            <InputError :message="error" />

            <div v-if="suggestion !== null" class="grid gap-3">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="grid content-start gap-1.5">
                        <span class="font-medium">Now</span>
                        <div
                            v-if="$slots.preview && !empty"
                            class="max-h-72 overflow-y-auto rounded-md border bg-background px-3 py-2 text-muted-foreground"
                            tabindex="0"
                            role="group"
                            aria-label="Now"
                        >
                            <slot name="preview" :html="text" />
                        </div>
                        <p
                            v-else
                            class="max-h-72 overflow-y-auto rounded-md border bg-background px-3 py-2 break-words whitespace-pre-wrap text-muted-foreground"
                        >
                            {{ empty ? 'This field is empty.' : text }}
                        </p>
                    </div>
                    <div class="grid content-start gap-1.5">
                        <template v-if="$slots.preview">
                            <span class="font-medium">Suggestion</span>
                            <div
                                class="max-h-72 overflow-y-auto rounded-md border bg-background px-3 py-2"
                                tabindex="0"
                                role="group"
                                aria-label="Suggestion"
                            >
                                <slot name="preview" :html="suggestion" />
                            </div>
                        </template>
                        <template v-else>
                            <Label :for="`${id}-suggestion`">Suggestion</Label>
                            <Textarea
                                :id="`${id}-suggestion`"
                                v-model="suggestion"
                                class="max-h-72 bg-background"
                            />
                        </template>
                    </div>
                </div>
                <p v-if="overflow" class="text-destructive">
                    The suggestion has {{ suggestion.length }} characters and
                    this field takes {{ maxLength }}. Shorten it first.
                </p>
                <div class="flex gap-2">
                    <Button
                        type="button"
                        size="sm"
                        :disabled="overflow"
                        @click="accept"
                    >
                        {{ empty ? 'Use it' : 'Replace my text' }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        @click="suggestion = null"
                    >
                        Dismiss
                    </Button>
                </div>
            </div>
        </section>
    </div>
</template>
