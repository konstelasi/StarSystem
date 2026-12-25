<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { copy } from '@/routes/admin/updates';

const page = usePage();
const error = computed(
    () => (page.props.errors as Record<string, string>).copy,
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>Copy of your database</CardTitle>
            <CardDescription>
                Your entries, models, settings and accounts in one file.
                Uploaded pictures and files are not in it. Copy the folder
                "storage" for those.
            </CardDescription>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <p class="text-sm text-muted-foreground">
                Keep the file somewhere safe. It holds email addresses and
                scrambled passwords.
            </p>
            <!-- A plain link, because an Inertia visit can't save a file. No
                 download attribute, or a password prompt on the way would be
                 saved as the file. -->
            <Button as-child variant="outline" class="self-start">
                <a :href="copy.url()" data-test="database-copy">
                    <Download />
                    Download a copy
                </a>
            </Button>
            <InputError :message="error" />
            <p class="text-sm text-muted-foreground">
                If the download breaks off, the site is too large for this.
                Export it in your host's control panel instead.
            </p>
        </CardContent>
    </Card>
</template>
