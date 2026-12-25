<script setup lang="ts">
import { InputError, Label } from '@starsystem/ui';

defineProps<{
    error?: string;
    disabled: boolean;
}>();

/** One line each, the old address and then the new one. */
const lines = defineModel<string>({ required: true });
</script>

<template>
    <details data-test="site-old-addresses">
        <summary class="frontend-summary">
            <h2 class="frontend-heading">Old addresses</h2>
        </summary>

        <div class="frontend-section">
            <p class="frontend-help">
                Renaming a published page here needs no line, since its old
                address is remembered. An address from another website also
                needs none when its last part is the address of one published
                page, so
                <code>/2024/05/hello/</code> leads to <code>/blog/hello</code>.
            </p>

            <div class="frontend-field">
                <Label for="site-old-addresses"
                    >If your last website had other addresses, write one per
                    line, the old one and then the new one. Visitors and search
                    engines are sent on.</Label
                >
                <textarea
                    id="site-old-addresses"
                    v-model="lines"
                    class="frontend-textarea frontend-lines"
                    rows="4"
                    wrap="off"
                    maxlength="200000"
                    spellcheck="false"
                    autocapitalize="off"
                    :disabled="disabled"
                    placeholder="/our-story.html /about
/shop https://shop.example.com"
                />
                <p class="frontend-note">
                    A page that exists is always shown, whatever a line says.
                </p>
                <InputError :message="error" />
            </div>
        </div>
    </details>
</template>
