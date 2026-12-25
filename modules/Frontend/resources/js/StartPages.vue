<script setup lang="ts">
import {
    Button,
    Checkbox,
    Input,
    InputError,
    Label,
    LeaveGuard,
    Spinner,
} from '@starsystem/ui';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ask, AskError } from './ask';

/**
 * A first draft of the pages of a new site, under the finished starter site.
 * The provider proposes a list and then writes the ticked pages one request at
 * a time. A page is saved only by the button under it.
 */
const props = defineProps<{
    plan_url: string;
    page_url: string;
    save_url: string;
}>();

const emit = defineEmits<{
    /** Whether a written page is neither saved nor left out yet. */
    unsaved: [value: boolean];
}>();

type Kind = 'home' | 'about' | 'contact' | 'new';

type Written = {
    blocks: unknown[];
    read: { label: string; lines: string[] }[];
    gaps: boolean;
};

type Page = {
    id: number;
    kind: Kind;
    title: string;
    purpose: string;
    fills: boolean;
    exists: boolean;
    take: boolean;
    state:
        | 'waiting'
        | 'writing'
        | 'written'
        | 'failed'
        | 'saving'
        | 'saved'
        | 'left';
    error: string;
    written: Written | null;
    url: string;
    published: boolean;
};

const about = ref('');
/** The description the list was proposed from, which the pages are written from. */
const told = ref('');
const pages = ref<Page[]>([]);
const writing = ref(false);
const planning = ref(false);
const error = ref('');
let gone = false;

/** What a screen reader is told, in a line that is always on the page. */
const said = ref('');
const box = ref<HTMLElement>();
const top = ref<HTMLElement>();
const cards = new Map<number, HTMLElement>();

const taken = computed(() => pages.value.filter((page) => page.take));

const ready = computed(
    () =>
        taken.value.length > 0 &&
        taken.value.every((page) => page.title.trim() !== ''),
);

const unsaved = computed(
    () =>
        writing.value &&
        taken.value.some((page) =>
            page.written !== null
                ? page.state !== 'saved' && page.state !== 'left'
                : page.state === 'waiting' || page.state === 'writing',
        ),
);

watch(unsaved, (value) => emit('unsaved', value));

/** Whether nothing is left to do with any of the pages. */
const settled = computed(() =>
    taken.value.every(
        (page) => page.state === 'saved' || page.state === 'left',
    ),
);

const progress = computed(() => {
    const at = taken.value.findIndex((page) => page.state === 'writing');

    if (at !== -1) {
        return `Writing ${taken.value[at].title}, ${at + 1} of ${taken.value.length}`;
    }

    return settled.value || taken.value.some((page) => page.state === 'waiting')
        ? ''
        : 'Writing is finished. Read each page before you save it.';
});

watch(progress, (value) => {
    if (value !== '') {
        said.value = value;
    }
});

function keepCard(id: number, card: unknown) {
    if (card instanceof HTMLElement) {
        cards.set(id, card);
    } else {
        cards.delete(id);
    }
}

/**
 * Puts the keyboard on a heading once the button that had it is gone. It stays
 * where it is for a person who has gone on to another part meanwhile.
 */
async function focusOn(
    heading: () => HTMLElement | null | undefined,
    from: () => HTMLElement | undefined,
) {
    await nextTick();
    const at = document.activeElement;

    if (at === null || at === document.body || from()?.contains(at)) {
        heading()?.focus();
    }
}

const focusTop = () =>
    focusOn(
        () => top.value,
        () => box.value,
    );

const focusCard = (page: Page) =>
    focusOn(
        () => cards.get(page.id)?.querySelector('h4'),
        () => cards.get(page.id),
    );

async function propose() {
    if (planning.value || about.value.trim() === '') {
        return;
    }

    planning.value = true;
    error.value = '';

    try {
        const answer = await ask<{
            pages: Pick<
                Page,
                'kind' | 'title' | 'purpose' | 'fills' | 'exists'
            >[];
        }>(props.plan_url, { about: about.value });

        told.value = about.value;
        pages.value = answer.pages.map((page, id) => ({
            ...page,
            id,
            // The home page is online already and a second page is rarely
            // wanted, so those are for the person to tick.
            take: page.kind !== 'home' && !page.exists,
            state: 'waiting',
            error: '',
            written: null,
            url: '',
            published: false,
        }));
    } catch (e) {
        error.value = e instanceof Error ? e.message : 'No answer came back.';
        said.value = error.value;
    } finally {
        planning.value = false;
    }

    await focusTop();
}

/** One request at a time, a page tried again waiting behind the others. */
let queue = Promise.resolve();

function enqueue(page: Page) {
    page.state = 'waiting';
    page.error = '';
    queue = queue.then(() => write(page));
}

async function write(page: Page) {
    if (gone || page.state !== 'waiting') {
        return;
    }

    page.state = 'writing';

    try {
        page.written = await ask<Written>(props.page_url, {
            about: told.value,
            title: page.title,
            purpose: page.purpose,
            home: page.kind === 'home',
        });
        page.state = 'written';
    } catch (e) {
        page.error = e instanceof Error ? e.message : 'No answer came back.';
        page.state = 'failed';
    }
}

function writeAll() {
    if (!ready.value) {
        return;
    }

    writing.value = true;
    taken.value.forEach(enqueue);
    focusTop();
}

function tryAgain(page: Page) {
    enqueue(page);
    focusCard(page);
}

function leaveOut(page: Page) {
    page.state = 'left';
    said.value = `${page.title} is left out.`;
    focusCard(page);
}

async function save(page: Page) {
    if (page.written === null || page.state === 'saving') {
        return;
    }

    page.state = 'saving';
    page.error = '';
    // Emptied first, so the same refusal is read out a second time too.
    said.value = '';

    try {
        const answer = await ask<{ url: string; published: boolean }>(
            props.save_url,
            {
                kind: page.kind,
                title: page.title,
                blocks: page.written.blocks,
            },
        );
        page.url = answer.url;
        page.published = answer.published;
        page.state = 'saved';
        said.value = page.published
            ? `${page.title} is saved, and visitors see it now.`
            : `${page.title} is saved as a draft.`;
    } catch (e) {
        // Saving again would make a second page if the first one arrived.
        page.error =
            e instanceof AskError && e.unanswered
                ? 'No answer came back, so the page may be saved already. Look at the list of pages before you save it again.'
                : e instanceof Error
                  ? e.message
                  : 'Nothing was saved.';
        page.state = 'written';
        said.value = `${page.title} was not saved. ${page.error}`;
    }

    await focusCard(page);
}

function startOver() {
    writing.value = false;
    pages.value = [];
    error.value = '';
    said.value = '';
    focusTop();
}

onBeforeUnmount(() => (gone = true));

// A part on the dashboard has no stylesheet of its own.
const part = {
    display: 'grid',
    gap: '0.75rem',
    borderTop: '1px solid var(--border)',
    paddingTop: '1rem',
};
const form = { display: 'grid', gap: '0.5rem', justifyItems: 'start' };
const list = {
    display: 'grid',
    gap: '1rem',
    listStyle: 'none',
    margin: 0,
    padding: 0,
};
const choice = { display: 'flex', gap: '0.75rem', alignItems: 'flex-start' };
const fields = { display: 'grid', gap: '0.25rem', flex: 1, minWidth: 0 };
const card = {
    display: 'grid',
    gap: '0.5rem',
    border: '1px solid var(--border)',
    borderRadius: 'var(--radius)',
    padding: '0.75rem',
    overflowWrap: 'anywhere' as const,
};
const row = { display: 'flex', flexWrap: 'wrap' as const, gap: '0.5rem' };
const area = {
    width: '100%',
    border: '1px solid var(--input)',
    borderRadius: 'var(--radius)',
    background: 'transparent',
    padding: '0.5rem 0.75rem',
    font: 'inherit',
    fontSize: '0.875rem',
};
const heading = { fontSize: '1rem', fontWeight: 600 };
const name = { fontSize: '0.875rem', fontWeight: 600 };
const text = { fontSize: '0.875rem' };
const quiet = { fontSize: '0.8125rem', color: 'var(--muted-foreground)' };
const link = { textDecoration: 'underline' };
// Read out and not seen. The dashboard doesn't load the module's stylesheet.
const spoken = {
    position: 'absolute' as const,
    width: '1px',
    height: '1px',
    overflow: 'hidden',
    clipPath: 'inset(50%)',
    whiteSpace: 'nowrap' as const,
};
</script>

<template>
    <div ref="box" :style="part" data-test="start-pages">
        <LeaveGuard :dirty="unsaved" />
        <h3 ref="top" :style="heading" tabindex="-1">
            Let AI write a first draft of your pages
        </h3>
        <p :style="spoken" aria-live="polite">{{ said }}</p>

        <form v-if="pages.length === 0" :style="form" @submit.prevent="propose">
            <Label for="start-about">
                Tell about the business in a few sentences
            </Label>
            <p id="start-about-hint" :style="quiet">
                What you do, for whom, where, and what makes people choose you.
                Leave out anything private, because the text goes to your AI
                provider.
            </p>
            <textarea
                id="start-about"
                v-model="about"
                :style="area"
                rows="4"
                maxlength="1500"
                aria-describedby="start-about-hint"
                :disabled="planning"
            />
            <InputError :message="error" />
            <Button type="submit" :disabled="planning || about.trim() === ''">
                <Spinner v-if="planning" />
                Propose pages
            </Button>
        </form>

        <form v-else-if="!writing" :style="form" @submit.prevent="writeAll">
            <ul :style="list">
                <li v-for="page in pages" :key="page.id" :style="choice">
                    <Checkbox
                        :id="`start-take-${page.id}`"
                        :model-value="page.take"
                        :aria-label="`Write the page ${page.title}`"
                        @update:model-value="(on) => (page.take = on === true)"
                    />
                    <div :style="fields">
                        <Input
                            v-model="page.title"
                            :aria-label="`Title of page ${page.id + 1}`"
                            maxlength="60"
                        />
                        <p :style="text">{{ page.purpose }}</p>
                        <p v-if="page.kind === 'home'" :style="quiet">
                            The home page is online, so visitors see this as
                            soon as you save.
                        </p>
                        <p v-else-if="page.fills" :style="quiet">
                            Fills the draft you already have.
                        </p>
                        <p v-else-if="page.exists" :style="quiet">
                            You already have this page. Writing it makes a
                            second one.
                        </p>
                    </div>
                </li>
            </ul>
            <p :style="quiet">Writing takes one AI request for each page.</p>
            <div :style="row">
                <Button type="submit" :disabled="!ready">
                    Write these pages
                </Button>
                <Button type="button" variant="ghost" @click="startOver">
                    Change the description
                </Button>
            </div>
        </form>

        <template v-else>
            <p :style="text">{{ progress }}</p>
            <article
                v-for="page in taken"
                :key="page.id"
                :ref="(el) => keepCard(page.id, el)"
                :style="card"
            >
                <h4 :style="name" tabindex="-1">{{ page.title }}</h4>

                <p v-if="page.state === 'waiting'" :style="quiet">
                    Waiting for its turn.
                </p>
                <p v-else-if="page.state === 'writing'" :style="row">
                    <Spinner />
                    <span :style="quiet">Being written.</span>
                </p>
                <p v-else-if="page.state === 'left'" :style="quiet">
                    Left out.
                </p>
                <template v-else-if="page.state === 'saved'">
                    <p :style="text">
                        {{
                            page.published
                                ? 'Saved. Visitors see it now.'
                                : 'Saved as a draft.'
                        }}
                        <a
                            :href="page.url"
                            :style="link"
                            target="_blank"
                            rel="noopener"
                            >Open</a
                        >
                    </p>
                    <p v-if="page.written?.gaps" :style="quiet">
                        It has gaps in square brackets for you to fill in.
                    </p>
                </template>
                <template v-else-if="page.state === 'failed'">
                    <InputError :message="page.error" />
                    <div :style="row">
                        <Button variant="outline" @click="tryAgain(page)">
                            Try again
                        </Button>
                        <Button variant="ghost" @click="leaveOut(page)">
                            Leave out
                        </Button>
                    </div>
                </template>
                <template v-else-if="page.written">
                    <div
                        v-for="(block, at) in page.written.read"
                        :key="at"
                        :style="fields"
                    >
                        <p :style="quiet">{{ block.label }}</p>
                        <p
                            v-for="(line, index) in block.lines"
                            :key="index"
                            :style="text"
                        >
                            {{ line }}
                        </p>
                    </div>
                    <p v-if="page.written.gaps" :style="quiet">
                        It has gaps in square brackets for you to fill in.
                    </p>
                    <p v-if="page.kind === 'home'" :style="quiet">
                        The home page is online, so visitors see this as soon as
                        you save.
                    </p>
                    <InputError :message="page.error" />
                    <div :style="row">
                        <Button
                            :disabled="page.state === 'saving'"
                            @click="save(page)"
                        >
                            <Spinner v-if="page.state === 'saving'" />
                            {{
                                page.kind === 'home'
                                    ? 'Save and show to visitors'
                                    : 'Save as a draft'
                            }}
                        </Button>
                        <Button
                            variant="ghost"
                            :disabled="page.state === 'saving'"
                            @click="leaveOut(page)"
                        >
                            Leave out
                        </Button>
                    </div>
                </template>
            </article>
            <div v-if="settled">
                <Button variant="outline" @click="startOver">
                    Propose more pages
                </Button>
            </div>
        </template>
    </div>
</template>
