<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import BackgroundWorkNotice from '@/components/BackgroundWorkNotice.vue';
import ModuleNotice from '@/components/ModuleNotice.vue';
import ReleaseNotice from '@/components/ReleaseNotice.vue';
import TwoFactorRemovedNotice from '@/components/TwoFactorRemovedNotice.vue';
import { Toaster } from '@/components/ui/sonner';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar" class="min-w-0 overflow-x-clip">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <ModuleNotice />
            <TwoFactorRemovedNotice />
            <ReleaseNotice />
            <BackgroundWorkNotice />
            <slot />
        </AppContent>
        <Toaster />
    </AppShell>
</template>
