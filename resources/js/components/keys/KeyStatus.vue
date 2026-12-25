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
            'border-warning-line bg-warning-wash text-warning':
                status === 'soon',
            'text-destructive': status === 'expired',
            'text-muted-foreground': status === 'revoked',
        }"
    >
        {{ labels[status] }}
    </Badge>
</template>
