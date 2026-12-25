<script setup lang="ts">
import { Input, InputError, Label } from '@starsystem/ui';

export type BusinessForm = {
    address: string;
    phone: string;
    email: string;
    hours: string;
    /** One web address a line. */
    links: string;
};

defineProps<{
    errors: Partial<Record<`business.${keyof BusinessForm}`, string>>;
    disabled: boolean;
}>();

const business = defineModel<BusinessForm>({ required: true });
</script>

<template>
    <section class="frontend-section" data-test="site-business">
        <div class="frontend-intro">
            <h2 class="frontend-heading">Business details</h2>
            <p class="frontend-help">
                All of these are optional. What you fill in is public. The
                default theme shows it at the bottom of every page, and search
                engines and AI assistants are told it too.
            </p>
        </div>

        <div class="frontend-field">
            <Label for="business-address">Address</Label>
            <textarea
                id="business-address"
                v-model="business.address"
                class="frontend-textarea"
                rows="3"
                maxlength="300"
                :disabled="disabled"
            />
            <InputError :message="errors['business.address']" />
        </div>

        <div class="frontend-fields">
            <div class="frontend-field">
                <Label for="business-phone">Phone</Label>
                <Input
                    id="business-phone"
                    v-model="business.phone"
                    type="tel"
                    maxlength="40"
                    autocomplete="off"
                    :disabled="disabled"
                />
                <InputError :message="errors['business.phone']" />
            </div>

            <div class="frontend-field">
                <Label for="business-email">Email</Label>
                <Input
                    id="business-email"
                    v-model="business.email"
                    inputmode="email"
                    maxlength="254"
                    autocomplete="off"
                    :disabled="disabled"
                />
                <InputError :message="errors['business.email']" />
            </div>
        </div>

        <div class="frontend-field">
            <Label for="business-hours">Opening hours</Label>
            <textarea
                id="business-hours"
                v-model="business.hours"
                class="frontend-textarea"
                rows="3"
                maxlength="500"
                :disabled="disabled"
                placeholder="Monday to Saturday, 8.00 to 17.00"
            />
            <p class="frontend-note">
                Write them the way you would on your door. They appear exactly
                as written.
            </p>
            <InputError :message="errors['business.hours']" />
        </div>

        <div class="frontend-field">
            <Label for="business-links">Social profiles</Label>
            <textarea
                id="business-links"
                v-model="business.links"
                class="frontend-textarea"
                rows="3"
                maxlength="2000"
                spellcheck="false"
                :disabled="disabled"
                placeholder="https://www.instagram.com/yourname"
            />
            <p class="frontend-note">One web address a line, up to 8.</p>
            <InputError :message="errors['business.links']" />
        </div>
    </section>
</template>
