<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Button, InputError, Spinner } from '@starsystem/ui';
import { nextTick, onBeforeUnmount, ref } from 'vue';
import StartPages from './StartPages.vue';

/** The offer of a starter site on the dashboard of a site with no models. */
const props = defineProps<{
    state: 'offer' | 'working' | 'done';
    start_url: string;
    close_url: string;
    site_url?: string;
    contact_url?: string;
    news_url?: string;
    /** A draft of more pages with AI help, or where to connect a provider. */
    write?:
        | { plan_url: string; page_url: string; save_url: string }
        | { connect_url: string }
        | null;
}>();

/** Whether a page AI help wrote is still waiting to be saved. */
const unsaved = ref(false);

/** Rounds two seconds apart, which gives the background work over a minute. */
const MOST_ROUNDS = 45;

const form = useForm({ start: '' });
const running = ref(false);
const stalled = ref(false);
let rounds = 0;
let timer: number | undefined;

function round() {
    let answered = false;

    rounds += 1;
    form.post(props.start_url, {
        preserveScroll: true,
        onSuccess: async () => {
            // Set before the wait, since onFinish may run during it.
            answered = true;

            // The new state reaches the props on the next render.
            await nextTick();

            if (props.state !== 'working') {
                running.value = false;
            } else if (rounds >= MOST_ROUNDS) {
                running.value = false;
                stalled.value = true;
            } else {
                timer = window.setTimeout(round, 2000);
            }
        },
        onError: () => {
            answered = true;
            running.value = false;
        },
        // An error page or a lost connection calls neither of the above.
        onFinish: () => {
            if (!answered) {
                running.value = false;
                stalled.value = true;
            }
        },
    });
}

function make() {
    rounds = 0;
    stalled.value = false;
    running.value = true;
    round();
}

function close() {
    // Closing takes the written pages with it.
    if (
        unsaved.value &&
        !window.confirm('Some pages are not saved yet. Close without them?')
    ) {
        return;
    }

    form.delete(props.close_url, { preserveScroll: true });
}

onBeforeUnmount(() => window.clearTimeout(timer));

// A module's page has its own stylesheet only, so this part brings its styles.
const box = {
    display: 'grid',
    gap: '0.75rem',
    maxWidth: '48rem',
    border: '1px solid var(--border)',
    borderRadius: 'var(--radius)',
    padding: '1rem',
};
const row = { display: 'flex', flexWrap: 'wrap' as const, gap: '0.5rem' };
const heading = { fontSize: '1rem', fontWeight: 600 };
const text = { fontSize: '0.875rem' };
const link = { textDecoration: 'underline' };
</script>

<template>
    <section :style="box" data-test="starter-site">
        <template v-if="state === 'done'">
            <h2 :style="heading">Your site is online</h2>
            <div :style="row">
                <Button as-child>
                    <a :href="site_url" target="_blank" rel="noopener"
                        >See the site</a
                    >
                </Button>
                <Button v-if="contact_url" variant="outline" as-child>
                    <a :href="contact_url">Write the Contact page</a>
                </Button>
                <Button v-if="news_url" variant="outline" as-child>
                    <a :href="news_url">Write some news</a>
                </Button>
                <Button
                    variant="ghost"
                    :disabled="form.processing"
                    @click="close"
                >
                    Close
                </Button>
            </div>
            <p v-if="write && 'connect_url' in write" :style="text">
                Connect an AI provider and it can write a first draft of your
                pages.
                <a :href="write.connect_url" :style="link">Open AI help</a>
            </p>
            <StartPages
                v-else-if="write"
                v-bind="write"
                @unsaved="unsaved = $event"
            />
        </template>

        <template v-else>
            <h2 :style="heading">Start with a small website</h2>
            <p :style="text">
                This makes two kinds of content, Pages and News, and puts a home
                page online. About and Contact are made as drafts for you to
                fill in. You can change or delete all of it later.
            </p>
            <p v-if="running" :style="{ ...text, ...row }" role="status">
                <Spinner />
                Making the starter site. This can take a minute.
            </p>
            <template v-else>
                <p v-if="stalled" :style="text" role="status">
                    The background work hasn't finished. Check the Health page,
                    then try again.
                </p>
                <InputError :message="form.errors.start" />
                <div :style="row">
                    <Button :disabled="form.processing" @click="make">
                        {{
                            state === 'working' || form.errors.start
                                ? 'Try again'
                                : 'Make the starter site'
                        }}
                    </Button>
                    <Button
                        v-if="state === 'working'"
                        variant="ghost"
                        :disabled="form.processing"
                        @click="close"
                    >
                        Close
                    </Button>
                </div>
            </template>
        </template>
    </section>
</template>
