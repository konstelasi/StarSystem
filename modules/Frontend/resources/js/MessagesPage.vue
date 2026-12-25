<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Button, PageBody, PageHeader } from '@starsystem/ui';
import { nextTick, ref } from 'vue';

type Message = {
    id: number;
    name: string;
    email: string;
    mailto: string;
    phone: string | null;
    message: string;
    at: string;
    unread: boolean;
    suspicious: boolean;
    mail_failed: boolean;
    read_url: string;
    delete_url: string;
};

const props = defineProps<{
    messages: Message[];
    /** Over the whole list, not only what is shown. */
    unread: number;
    /** When the form turned people away in the last day, having taken all it takes. */
    full_at: string | null;
    read_all_url: string;
    /** The newest message there is, on whichever page. Null without any. */
    newest_id: number | null;
    older_url: string | null;
    /** Null on the first page. */
    newest_url: string | null;
}>();

const form = useForm({});
const readAll = useForm<{ up_to: number | null }>({ up_to: null });
/** The message whose deletion is being asked about a second time. */
const deleting = ref<number | null>(null);

function markRead(url: string) {
    form.post(url, { preserveScroll: true });
}

/** Only what was there when the list was opened, so a later message stays new. */
function markAllRead() {
    readAll.up_to = props.newest_id;
    readAll.post(props.read_all_url, { preserveScroll: true });
}

// Each pair of buttons replaces the other, so the focus is handed over.
async function ask(id: number | null, button: string) {
    deleting.value = id;
    await nextTick();
    document.getElementById(button)?.focus();
}

// The pressed button goes with its message, so the heading takes the focus.
async function focusHeading() {
    await nextTick();
    const heading = document.querySelector('h1');

    if (heading) {
        heading.tabIndex = -1;
        heading.focus();
    }
}

function remove(url: string) {
    form.delete(url, {
        preserveScroll: true,
        onSuccess: () => {
            deleting.value = null;
            void focusHeading();
        },
    });
}

const when = (iso: string) => new Date(iso).toLocaleString();
</script>

<template>
    <PageBody>
        <PageHeader
            title="Messages"
            description="What visitors sent through the contact form. Messages are deleted after a year."
        >
            <template #actions>
                <Button
                    v-if="unread > 0"
                    variant="outline"
                    :disabled="readAll.processing"
                    @click="markAllRead"
                >
                    Mark all as read
                </Button>
            </template>
        </PageHeader>

        <p v-if="full_at" class="frontend-help">
            The form took 200 messages in a day, so later visitors were asked to
            come back.
        </p>

        <p v-if="messages.length === 0" class="frontend-help">
            No messages yet. To get some, put the contact form on a page under
            Site.
        </p>

        <ul v-else class="frontend-messages">
            <li
                v-for="item in messages"
                :key="item.id"
                class="frontend-message"
                data-test="message"
            >
                <p class="frontend-message-from">
                    <span :class="{ 'frontend-unread': item.unread }">{{
                        item.name
                    }}</span>
                    <span v-if="item.unread" class="frontend-meta">New</span>
                    <a :href="item.mailto">{{ item.email }}</a>
                    <span v-if="item.phone">{{ item.phone }}</span>
                    <time class="frontend-meta" :datetime="item.at">{{
                        when(item.at)
                    }}</time>
                </p>
                <p v-if="item.suspicious" class="frontend-note">
                    This looks like spam. It holds many web addresses, so it was
                    not sent by email. Open none of them unless you know the
                    sender.
                </p>
                <p v-if="item.mail_failed" class="frontend-note">
                    The email about this message couldn't be sent.
                </p>
                <p class="frontend-message-text">{{ item.message }}</p>
                <div class="frontend-message-actions">
                    <template v-if="deleting === item.id">
                        <Button
                            variant="destructive"
                            :aria-label="`Delete for good the message from ${item.name}`"
                            :disabled="form.processing"
                            @click="remove(item.delete_url)"
                        >
                            Delete for good
                        </Button>
                        <Button
                            :id="`message-keep-${item.id}`"
                            variant="ghost"
                            :aria-label="`Keep the message from ${item.name}`"
                            @click="ask(null, `message-delete-${item.id}`)"
                        >
                            Keep
                        </Button>
                    </template>
                    <template v-else>
                        <Button
                            v-if="item.unread"
                            variant="outline"
                            :aria-label="`Mark as read the message from ${item.name}`"
                            :disabled="form.processing"
                            @click="markRead(item.read_url)"
                        >
                            Mark as read
                        </Button>
                        <Button
                            :id="`message-delete-${item.id}`"
                            variant="ghost"
                            :aria-label="`Delete the message from ${item.name}`"
                            @click="ask(item.id, `message-keep-${item.id}`)"
                        >
                            Delete
                        </Button>
                    </template>
                </div>
            </li>
        </ul>

        <p v-if="older_url || newest_url" class="frontend-message-actions">
            <Button v-if="newest_url" variant="outline" as-child>
                <a :href="newest_url">Newest messages</a>
            </Button>
            <Button v-if="older_url" variant="outline" as-child>
                <a :href="older_url">Older messages</a>
            </Button>
        </p>
    </PageBody>
</template>
