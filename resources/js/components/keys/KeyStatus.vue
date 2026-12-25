<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import type { ApiKeyRow } from '@/types/keys';

defineProps<{ status: ApiKeyRow['status'] }>();

const labels = {
    active: 'Active',
    soon: 'Expires soon',
    expired: 'Expired',
    revoked: 'Revoked',
};
</script>

<template>
    <Badge
        variant="outline"
        :class="{
            'border-amber-500/60 text-amber-700 dark:text-amber-400':
                status === 'soon',
            'text-destructive': status === 'expired',
            'text-muted-foreground': status === 'revoked',
        }"
    >
        {{ labels[status] }}
    </Badge>
</template>
