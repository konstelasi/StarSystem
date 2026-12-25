<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAbilities } from '@/composables/useAbilities';
import type { VersionLimits } from '@/lib/entryVersions';
import { update } from '@/routes/admin/entry-history';

/**
 * How long this site keeps old versions, in a sentence, and a small form for
 * whoever may change it. It holds for every entry of the site.
 */
const limits = defineModel<VersionLimits>({ required: true });

const { can } = useAbilities();
const editing = ref(false);
const form = useForm({ ...limits.value });

const sentence = computed(() => {
    const { days, count } = limits.value;
    const long =
        days === 0
            ? 'Old versions are kept for good'
            : `Old versions are removed ${days} ${days === 1 ? 'day' : 'days'} after they were replaced`;

    return `${long}, and only the newest ${count} of each entry stay.`;
});

function edit() {
    form.days = limits.value.days;
    form.count = limits.value.count;
    form.clearErrors();
    editing.value = true;
}

function save() {
    form.put(update().url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            limits.value = {
                days: Number(form.days),
                count: Number(form.count),
            };
            editing.value = false;
        },
    });
}
</script>

<template>
    <form v-if="editing" class="grid gap-3 text-sm" @submit.prevent="save">
        <div class="grid gap-1.5">
            <Label for="history-days">Days to keep a replaced version</Label>
            <Input
                id="history-days"
                v-model="form.days"
                type="number"
                min="0"
                max="3650"
                required
            />
            <p class="text-xs text-muted-foreground">0 keeps them for good.</p>
            <InputError :message="form.errors.days" />
        </div>
        <div class="grid gap-1.5">
            <Label for="history-count">Most old versions of one entry</Label>
            <Input
                id="history-count"
                v-model="form.count"
                type="number"
                min="1"
                max="1000"
                required
            />
            <InputError :message="form.errors.count" />
        </div>
        <p class="text-xs text-muted-foreground">
            This holds for every entry on the site.
        </p>
        <div class="flex gap-2">
            <Button type="submit" size="sm" :disabled="form.processing">
                Save
            </Button>
            <Button
                type="button"
                size="sm"
                variant="ghost"
                @click="editing = false"
            >
                Cancel
            </Button>
        </div>
    </form>
    <p v-else class="text-xs text-muted-foreground">
        {{ sentence }}
        <button
            v-if="can('history.update')"
            type="button"
            class="font-medium text-foreground underline underline-offset-4"
            @click="edit"
        >
            Change
        </button>
    </p>
</template>
