<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import AccountController from '@/actions/App/Http/Controllers/Admin/AccountController';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import ResetLinkDialog from '@/components/users/ResetLinkDialog.vue';
import type { ResetLink } from '@/components/users/ResetLinkDialog.vue';
import { accounts as accountsPage } from '@/routes/admin';

type Account = {
    id: number;
    name: string;
    email: string;
    twoFactor: boolean;
};

const props = defineProps<{
    accounts: {
        data: Account[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    search: string;
    mailConfigured: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Accounts', href: accountsPage() }],
    },
});

const q = ref(props.search);

const find = () =>
    router.get(accountsPage().url, q.value ? { q: q.value } : {}, {
        preserveState: true,
        replace: true,
    });

// A link that couldn't be emailed comes back once, to be passed on.
const linkOpen = ref(false);
const shown = ref<ResetLink | null>(null);
const page = usePage();
watch(
    () => page.flash,
    (flash) => {
        const reset = (flash as { reset?: ResetLink } | undefined)?.reset;

        if (reset) {
            shown.value = reset;
            linkOpen.value = true;
        }
    },
    { immediate: true },
);

const resetLink = (account: Account) =>
    router.post(
        AccountController.resetLink(account.id).url,
        {},
        { preserveScroll: true },
    );

// The account stays set as the dialog closes, so its title keeps the name.
const asking = ref<Account | null>(null);
const open = ref(false);
const form = useForm({ current_password: '' });

function ask(account: Account) {
    form.reset();
    form.clearErrors();
    asking.value = account;
    open.value = true;
}

function turnOff() {
    if (!asking.value) {
        return;
    }

    form.delete(AccountController.removeTwoFactor(asking.value.id).url, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
        onFinish: () => form.reset(),
    });
}
</script>

<template>
    <Head title="Accounts" />

    <PageBody>
        <PageHeader
            title="Accounts"
            description="Help someone who can't get in. These actions reach the account on every site."
        />

        <form class="flex max-w-md gap-2" @submit.prevent="find">
            <Input
                v-model="q"
                aria-label="Search accounts"
                placeholder="Name or email"
            />
            <Button type="submit" variant="secondary">Search</Button>
        </form>

        <p
            v-if="accounts.data.length === 0"
            class="text-sm text-muted-foreground"
        >
            No other accounts {{ search ? 'match that search' : 'yet' }}.
        </p>

        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="account in accounts.data"
                :key="account.id"
                class="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
            >
                <div class="min-w-0">
                    <p class="flex flex-wrap items-center gap-2 text-sm">
                        {{ account.name }}
                        <Badge v-if="account.twoFactor" variant="outline">
                            Two-factor on
                        </Badge>
                    </p>
                    <p class="truncate text-sm text-muted-foreground">
                        {{ account.email }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        :aria-label="`${mailConfigured ? 'Email' : 'Make'} a reset link for ${account.name}`"
                        @click="resetLink(account)"
                    >
                        {{
                            mailConfigured
                                ? 'Email a reset link'
                                : 'Make a reset link'
                        }}
                    </Button>
                    <Button
                        v-if="account.twoFactor"
                        size="sm"
                        variant="outline"
                        :aria-label="`Turn off two-factor for ${account.name}`"
                        @click="ask(account)"
                    >
                        Turn off two-factor
                    </Button>
                </div>
            </li>
        </ul>

        <div
            v-if="accounts.prev_page_url || accounts.next_page_url"
            class="flex gap-2"
        >
            <Button v-if="accounts.prev_page_url" variant="ghost" as-child>
                <Link :href="accounts.prev_page_url">Previous</Link>
            </Button>
            <Button v-if="accounts.next_page_url" variant="ghost" as-child>
                <Link :href="accounts.next_page_url">Next</Link>
            </Button>
        </div>

        <ResetLinkDialog v-model:open="linkOpen" :reset="shown" />

        <Dialog v-model:open="open">
            <DialogContent>
                <form class="grid gap-4" @submit.prevent="turnOff">
                    <DialogHeader class="space-y-3">
                        <DialogTitle>
                            Turn off two-factor for {{ asking?.name }}
                        </DialogTitle>
                        <DialogDescription>
                            Make sure it is really {{ asking?.name }} asking,
                            for example by calling them. Their password stays,
                            every device of theirs is signed out, and they are
                            told.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-2">
                        <Label for="current_password">Your password</Label>
                        <PasswordInput
                            id="current_password"
                            v-model="form.current_password"
                            name="current_password"
                            autocomplete="current-password"
                        />
                        <InputError :message="form.errors.current_password" />
                    </div>
                    <DialogFooter class="gap-2">
                        <DialogClose as-child>
                            <Button type="button" variant="secondary">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            :disabled="form.processing"
                        >
                            Turn it off
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </PageBody>
</template>
