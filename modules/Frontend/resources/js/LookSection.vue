<script setup lang="ts">
import { Button, FilePicker, Input, InputError, Label } from '@starsystem/ui';
import { computed, ref } from 'vue';

const props = defineProps<{
    /** The address of the logo chosen when the page was opened, or null. */
    logoUrl: string | null;
    errors: { logo?: string; color?: string };
    disabled: boolean;
}>();

/** The file id of the logo, or an empty string for none. */
const logo = defineModel<string>('logo', { required: true });
/** As "#rrggbb", or an empty string for the theme's own. */
const color = defineModel<string>('color', { required: true });

const picking = ref(false);
/** The logo whose address is known, and that address. */
const shown = ref({ uuid: logo.value, url: props.logoUrl });

const preview = computed(() =>
    logo.value === shown.value.uuid ? shown.value.url : null,
);

function picked(uuids: string[], files: { url: string }[]) {
    logo.value = uuids[0] ?? '';
    shown.value = { uuid: logo.value, url: files[0]?.url ?? null };
}

/** The color square has no empty state, so it shows gray for none. */
const swatch = computed(() =>
    /^#[0-9a-f]{6}$/i.test(color.value) ? color.value : '#888888',
);
</script>

<template>
    <section class="frontend-section" data-test="site-look">
        <div class="frontend-intro">
            <h2 class="frontend-heading">Logo and color</h2>
            <p class="frontend-help">
                Both are optional. The theme decides where they show.
            </p>
        </div>

        <div class="frontend-field">
            <span class="frontend-strong">Logo</span>
            <img
                v-if="logo !== '' && preview !== null"
                class="frontend-logo"
                :src="preview"
                alt="The chosen logo"
            />
            <p v-else-if="logo !== ''" class="frontend-note">
                The chosen file is in the trash, so the site's name shows. The
                logo comes back if the file is restored.
            </p>
            <div class="frontend-actions">
                <FilePicker
                    v-model:open="picking"
                    :accept="['image']"
                    :selected="logo === '' ? [] : [logo]"
                    title="Choose a logo"
                    @select="picked"
                />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-test="choose-logo"
                    :disabled="disabled"
                    @click="picking = true"
                >
                    Choose a picture
                </Button>
                <Button
                    v-if="logo !== ''"
                    type="button"
                    variant="ghost"
                    size="sm"
                    :disabled="disabled"
                    @click="logo = ''"
                >
                    Remove the logo
                </Button>
            </div>
            <InputError :message="errors.logo" />
        </div>

        <div class="frontend-field">
            <Label for="site-color">Main color</Label>
            <div class="frontend-color">
                <input
                    type="color"
                    class="frontend-swatch"
                    aria-label="Pick the main color"
                    :value="swatch"
                    :disabled="disabled"
                    @input="color = ($event.target as HTMLInputElement).value"
                />
                <Input
                    id="site-color"
                    v-model="color"
                    maxlength="7"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="#0b5c6b"
                    :disabled="disabled"
                />
            </div>
            <p class="frontend-note">
                The default theme uses it for links and buttons. Where it would
                be hard to read, a darker or lighter shade of it is used. Leave
                it empty for the theme's own.
            </p>
            <InputError :message="errors.color" />
        </div>
    </section>
</template>
