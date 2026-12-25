<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { ShieldOff } from '@lucide/vue';
import { computed } from 'vue';
import TwoFactorNoticeController from '@/actions/App/Http/Controllers/Settings/TwoFactorNoticeController';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';

/**
 * Says the install owner turned this account's two-factor sign-in off. It
 * stays until the person closes it.
 */
const page = usePage();
const removedAt = computed(
    () => page.props.twoFactorRemovedAt as string | null | undefined,
);

const close = () =>
    router.delete(TwoFactorNoticeController().url, { preserveScroll: true });
</script>

<template>
    <div v-if="removedAt" class="px-4 pt-4">
        <Alert variant="destructive">
            <ShieldOff />
            <AlertTitle>Your two-factor sign-in was turned off</AlertTitle>
            <AlertDescription>
                <p>
                    The person who runs this installation turned it off on
                    {{ new Date(removedAt).toLocaleString() }}. If you didn't
                    ask for that, change your password now and tell them.
                </p>
                <Button size="sm" variant="outline" class="mt-2" @click="close">
                    I understand
                </Button>
            </AlertDescription>
        </Alert>
    </div>
</template>
