<script setup lang="ts">
import {
    Input,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@starsystem/ui';
import { computed } from 'vue';
import { pageChoices } from './sitePages';
import type { RootPage } from './sitePages';

const props = defineProps<{
    id: string;
    /** The pages to choose from, or null when the address has to be typed. */
    pages: RootPage[] | null;
    /** Whether the drafts are among them. */
    drafts: boolean;
    /** The first choice, which stands for no page. */
    none: string;
    placeholder: string;
    disabled?: boolean;
}>();

/** The page's address, or an empty string for none. */
const address = defineModel<string>({ required: true });

/** Stands for no page, since a choice can't be empty and no address starts so. */
const NONE = '-none';

const choices = computed(() =>
    pageChoices(props.pages ?? [], address.value, props.drafts),
);
</script>

<template>
    <Select
        v-if="pages !== null"
        :model-value="address === '' ? NONE : address"
        :disabled="disabled"
        @update:model-value="
            (value) => (address = value === NONE ? '' : String(value))
        "
    >
        <SelectTrigger :id="id" class="frontend-wide">
            <SelectValue />
        </SelectTrigger>
        <SelectContent>
            <SelectItem :value="NONE">{{ none }}</SelectItem>
            <SelectItem
                v-for="choice in choices"
                :key="choice.value"
                :value="choice.value"
            >
                {{ choice.label }}
            </SelectItem>
        </SelectContent>
    </Select>
    <Input
        v-else
        :id="id"
        v-model="address"
        autocomplete="off"
        spellcheck="false"
        maxlength="120"
        :placeholder="placeholder"
        :disabled="disabled"
    />
</template>
