<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    id: string;
    days: number;
    min: number;
    /** Where the new number of days is sent. */
    url: string;
}>();

const form = useForm({ days: props.days });

function save() {
    form.put(props.url, { preserveScroll: true });
}
</script>

<template>
    <form class="grid gap-1.5" @submit.prevent="save">
        <Label :for="id" class="text-xs text-muted-foreground">Days</Label>
        <div class="flex items-center gap-2">
            <Input
                :id="id"
                v-model.number="form.days"
                type="number"
                class="w-28"
                required
                :min="min"
                max="36500"
            />
            <Button type="submit" variant="outline" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                Save
            </Button>
        </div>
        <InputError :message="form.errors.days" />
    </form>
</template>
