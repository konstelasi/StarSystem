<script setup lang="ts">
import { Input } from '@/components/ui/input';

defineProps<{
    id: string;
    zones: string[];
    disabled?: boolean;
}>();

const zone = defineModel<string>({ required: true });
</script>

<template>
    <!-- A list to type into: there are too many zones to scroll through. -->
    <Input
        :id="id"
        v-model="zone"
        name="timezone"
        :list="`${id}-zones`"
        :disabled="disabled"
        required
        autocomplete="off"
        spellcheck="false"
        placeholder="Asia/Jakarta"
    />
    <datalist :id="`${id}-zones`">
        <option v-for="name in zones" :key="name" :value="name" />
    </datalist>
</template>
