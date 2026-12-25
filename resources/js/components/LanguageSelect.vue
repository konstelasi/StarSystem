<script setup lang="ts">
export type Language = { code: string; name: string };

defineProps<{
    id: string;
    languages: Language[];
    disabled?: boolean;
}>();

const language = defineModel<string>({ required: true });
</script>

<template>
    <select
        :id="id"
        v-model="language"
        name="locale"
        :disabled="disabled"
        class="h-9 w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-1 text-base outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 md:text-sm dark:bg-input/30"
    >
        <option
            v-for="option in languages"
            :key="option.code"
            :value="option.code"
        >
            {{ option.name }}
        </option>
    </select>
</template>
