<script setup lang="ts">
import { Input, InputError, Label } from '@starsystem/ui';
import PagePicker from './PagePicker.vue';
import type { RootPage } from './sitePages';

export type ContactFields = {
    /** The address of the page that shows the form, or empty for no form. */
    page: string;
    email: string;
    note: string;
};

defineProps<{
    errors: Partial<Record<`contact.${keyof ContactFields}`, string>>;
    disabled: boolean;
    hasRoot: boolean;
    /** The pages to choose from, or null to type the address. */
    pages: RootPage[] | null;
    drafts: boolean;
    mail: boolean;
    mayChooseRecipient: boolean;
    /** The chosen theme's name when it never prints the form. */
    hiddenBy: string | null;
    /** The saved page's address when no published page has it. */
    missingPage: string | null;
}>();

const contact = defineModel<ContactFields>({ required: true });
</script>

<template>
    <section class="frontend-section" data-test="site-contact">
        <div class="frontend-intro">
            <h2 class="frontend-heading">Contact form</h2>
            <p class="frontend-help">
                Visitors send you a message with their name, email address and,
                if they like, phone number. You read it under Messages, and it
                is deleted after a year.
            </p>
        </div>

        <p v-if="hiddenBy" class="frontend-note" role="status">
            The theme {{ hiddenBy }} doesn't show contact forms, so visitors
            don't see it.
        </p>

        <p v-if="missingPage" class="frontend-note" role="status">
            The contact form isn't shown, because no published page has the
            address <code>{{ missingPage }}</code
            >.
        </p>

        <div class="frontend-field">
            <Label for="contact-page">Page with the contact form</Label>
            <PagePicker
                id="contact-page"
                v-model="contact.page"
                :pages="pages"
                :drafts="drafts"
                none="No form"
                placeholder="contact"
                :disabled="disabled || !hasRoot"
            />
            <p v-if="!hasRoot" class="frontend-note">
                Under Pages and menu, leave one model's address empty first.
            </p>
            <p v-else-if="pages !== null" class="frontend-note">
                The form shows once that page is published.
            </p>
            <p v-else class="frontend-note">
                The address of a page right after your domain, such as
                <code>contact</code>. The form shows once that page is
                published. Leave it empty for no form.
            </p>
            <InputError :message="errors['contact.page']" />
        </div>

        <div class="frontend-field">
            <Label for="contact-email">Send new messages to (optional)</Label>
            <Input
                id="contact-email"
                v-model="contact.email"
                inputmode="email"
                autocomplete="off"
                maxlength="190"
                placeholder="hello@example.com"
                :disabled="disabled || !mayChooseRecipient"
            />
            <p v-if="!mayChooseRecipient" class="frontend-note">
                Only someone who may read messages can change this.
            </p>
            <p v-if="!mail" class="frontend-note">
                This install can't send email yet, so messages only show up
                under Messages.
            </p>
            <InputError :message="errors['contact.email']" />
        </div>

        <div class="frontend-field">
            <Label for="contact-note"
                >A sentence under the form (optional)</Label
            >
            <Input
                id="contact-note"
                v-model="contact.note"
                autocomplete="off"
                maxlength="300"
                placeholder="We answer within two days."
                :disabled="disabled"
            />
            <InputError :message="errors['contact.note']" />
        </div>
    </section>
</template>
