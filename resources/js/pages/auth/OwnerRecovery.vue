<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import OwnerRecoveryController from '@/actions/App/Http/Controllers/Auth/OwnerRecoveryController';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { login } from '@/routes';

defineOptions({
    layout: {
        title: 'Owner recovery',
        description: 'For the person who owns this installation',
    },
});

defineProps<{
    done: { fileRemoved: boolean } | null;
    value?: string;
    fileName?: string;
    folder?: string;
    minutes?: number;
    /** Set only once the file matches. */
    email?: string | null;
    passwordRules?: string | null;
}>();
</script>

<template>
    <Head title="Owner recovery" />

    <div v-if="done" class="grid gap-4 text-sm">
        <p>
            Your new password is set, two-factor sign-in is off and every device
            was signed out.
        </p>
        <p v-if="!done.fileRemoved">
            The recovery file couldn't be deleted. It no longer works, and you
            should remove it with your file manager.
        </p>
        <p>
            After signing in, change the email address if someone else can read
            that mailbox. Check the people and API keys of the site too, because
            whoever held the account may have added some.
        </p>
        <Button as-child>
            <TextLink :href="login()">Go to the sign-in page</TextLink>
        </Button>
    </div>

    <Form
        v-else-if="email"
        v-bind="OwnerRecoveryController.store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        class="grid gap-4"
        v-slot="{ errors, processing }"
    >
        <p class="text-sm">
            Choose a new password for <strong>{{ email }}</strong
            >. This turns two-factor sign-in off and signs out every device.
        </p>
        <InputError :message="errors.file" />
        <div class="grid gap-2">
            <Label for="password">New password</Label>
            <PasswordInput
                id="password"
                name="password"
                autocomplete="new-password"
                :passwordrules="passwordRules ?? undefined"
                required
            />
            <InputError :message="errors.password" />
        </div>
        <div class="grid gap-2">
            <Label for="password_confirmation">Type it again</Label>
            <PasswordInput
                id="password_confirmation"
                name="password_confirmation"
                autocomplete="new-password"
                required
            />
        </div>
        <Button :disabled="processing">Set the new password</Button>
    </Form>

    <div v-else class="grid gap-4 text-sm">
        <p>
            Prove you control the hosting. Using your host's file manager,
            create a file named <code>{{ fileName }}</code> in the
            <code>{{ folder }}</code> folder of StarSystem, paste this value
            into it and save.
        </p>
        <code class="rounded-md border p-3 break-all select-all">{{
            value
        }}</code>
        <p class="text-muted-foreground">
            The value works for {{ minutes }} minutes and only in this browser,
            so keep this page open.
        </p>
        <Form
            v-bind="OwnerRecoveryController.check.form()"
            class="grid gap-2"
            v-slot="{ errors, processing }"
        >
            <InputError :message="errors.file" />
            <Button :disabled="processing">I have saved the file</Button>
        </Form>
        <TextLink :href="login()" class="text-center">Back to sign in</TextLink>
    </div>
</template>
