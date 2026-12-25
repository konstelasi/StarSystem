<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import type { Language } from '@/components/LanguageSelect.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TimezoneInput from '@/components/TimezoneInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import InstallLayout from '@/layouts/InstallLayout.vue';
import { pickLanguage } from '@/lib/language';
import { store } from '@/routes/install/admin';

defineOptions({ layout: InstallLayout });

const props = defineProps<{
    defaults: { site_name: string; app_url: string; site_kind: string };
    timezones: string[];
    languages: Language[];
}>();

/** The browser's zone, which is most likely the owner's and the site's. */
const timezone = ref(Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC');

const language = ref(
    pickLanguage(
        navigator.languages,
        props.languages.map((option) => option.code),
    ),
);

const kinds = [
    {
        value: 'website',
        label: 'A website',
        help: 'Visitors read your pages at this address.',
    },
    {
        value: 'headless',
        label: 'Content only (headless)',
        help: 'Your own app or site reads the content. This one has no public pages.',
    },
];
</script>

<template>
    <Head title="Your account" />

    <div class="flex flex-col gap-6">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight">
                Name your site and create your account
            </h1>
            <p class="text-sm text-muted-foreground">
                This account manages everything on the site. You can change all
                of it later.
            </p>
        </header>

        <Form
            v-bind="store.form()"
            :reset-on-error="['password', 'password_confirmation']"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-6"
        >
            <div class="grid gap-2">
                <Label for="site_name">Site name</Label>
                <Input
                    id="site_name"
                    name="site_name"
                    required
                    v-focus
                    :default-value="defaults.site_name"
                />
                <InputError :message="errors.site_name" />
            </div>

            <div class="grid gap-2">
                <Label for="app_url">Site address</Label>
                <Input
                    id="app_url"
                    name="app_url"
                    type="url"
                    required
                    :default-value="defaults.app_url"
                />
                <p class="text-xs text-muted-foreground">
                    The address visitors type to reach this site. Use https://
                    if your host gives you a certificate.
                </p>
                <InputError :message="errors.app_url" />
            </div>

            <fieldset class="grid gap-2 text-sm">
                <legend class="mb-2 font-medium">What is this site?</legend>
                <label
                    v-for="kind in kinds"
                    :key="kind.value"
                    class="flex items-start gap-2"
                >
                    <input
                        type="radio"
                        name="site_kind"
                        class="mt-1 accent-primary"
                        :value="kind.value"
                        :checked="kind.value === defaults.site_kind"
                    />
                    <span>
                        {{ kind.label }}
                        <span class="block text-xs text-muted-foreground">
                            {{ kind.help }}
                        </span>
                    </span>
                </label>
                <InputError :message="errors.site_kind" />
            </fieldset>

            <div class="grid gap-2">
                <Label for="timezone">Time zone</Label>
                <TimezoneInput
                    id="timezone"
                    v-model="timezone"
                    :zones="timezones"
                />
                <InputError :message="errors.timezone" />
            </div>

            <div class="grid gap-2">
                <Label for="locale">Language</Label>
                <LanguageSelect
                    id="locale"
                    v-model="language"
                    :languages="languages"
                />
                <p class="text-xs text-muted-foreground">
                    The language your content is in. Browsers, search engines
                    and screen readers use it, and dates are written in it. The
                    admin stays in English.
                </p>
                <InputError :message="errors.locale" />
            </div>

            <div class="grid gap-2">
                <Label for="name">Your name</Label>
                <Input id="name" name="name" required autocomplete="name" />
                <InputError :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="email">Your email address</Label>
                <Input
                    id="email"
                    name="email"
                    type="email"
                    required
                    autocomplete="email"
                    placeholder="email@example.com"
                />
                <InputError :message="errors.email" />
            </div>

            <div class="grid gap-2">
                <Label for="password">Password</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    autocomplete="new-password"
                />
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">Password again</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    required
                    autocomplete="new-password"
                />
            </div>

            <Button
                type="submit"
                class="w-full"
                :disabled="processing"
                data-test="finish-button"
            >
                <Spinner v-if="processing" />
                Finish installing
            </Button>
        </Form>
    </div>
</template>
