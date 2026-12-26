<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { show as guide } from '@/routes/admin/guides';
import { destroy, edit, update } from '@/routes/admin/preview-address';
import { index as publicAccess } from '@/routes/admin/public-access';

const props = defineProps<{
    address: string | null;
    /** Whoever can't view every model's entries can't set where they go. */
    viewsEveryModel: boolean;
    hasPublicModel: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Preview address', href: edit() }],
    },
});

const { can } = useAbilities();
const mayOffer = computed(() => can('keys.create'));
const editable = computed(() => mayOffer.value && props.viewsEveryModel);

const form = useForm({ address: props.address ?? '' });
const asking = ref(false);
const removing = ref(false);

/** The field follows what is saved, which the server may have trimmed. */
function refill() {
    form.defaults({ address: props.address ?? '' });
    form.reset();
    form.clearErrors();
}

function save() {
    form.put(update().url, { preserveScroll: true, onSuccess: refill });
}

function remove() {
    router.visit(destroy(), {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (removing.value = true),
        onSuccess: refill,
        onFinish: () => {
            removing.value = false;
            asking.value = false;
        },
    });
}
</script>

<template>
    <Head title="Preview address" />

    <PageBody>
        <PageHeader
            title="Preview address"
            description="If your website is built outside StarSystem, a draft can be opened there before it is published. Write the address of the page of your website that shows previews."
        />

        <div class="grid max-w-2xl gap-6">
            <p class="text-sm text-muted-foreground">
                Each preview lets that website read one entry for an hour.
                Everything your team previews goes to this address, so use only
                a website you trust.
                <Link
                    :href="guide('content-api')"
                    class="text-foreground underline underline-offset-4"
                >
                    How your website shows a preview
                </Link>
            </p>

            <p
                v-if="!hasPublicModel"
                class="rounded-lg border px-4 py-3 text-sm text-muted-foreground"
            >
                No model is open to everyone yet, so no entry has a preview.
                Open one under
                <Link
                    v-if="can('public_access.view')"
                    :href="publicAccess()"
                    class="text-foreground underline underline-offset-4"
                    >Public access</Link
                ><template v-else>Public access</template>.
            </p>

            <form class="grid gap-3" @submit.prevent="save">
                <div class="grid gap-2">
                    <Label for="address">Address</Label>
                    <Input
                        id="address"
                        v-model="form.address"
                        inputmode="url"
                        placeholder="https://www.example.com/preview"
                        autocapitalize="off"
                        spellcheck="false"
                        :disabled="!editable"
                    />
                    <p
                        v-if="mayOffer && !viewsEveryModel"
                        class="text-xs text-muted-foreground"
                    >
                        You need to be able to view the entries of every model
                        to set this, because they are previewed there.
                    </p>
                    <p v-if="address" class="text-xs text-muted-foreground">
                        Changing or removing the address ends the previews that
                        are open now.
                    </p>
                    <InputError :message="form.errors.address" />
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-if="editable"
                        type="submit"
                        :disabled="form.processing || form.address === ''"
                    >
                        <Spinner v-if="form.processing" />
                        Save
                    </Button>
                    <Button
                        v-if="address && can('keys.revoke')"
                        type="button"
                        variant="outline"
                        @click="asking = true"
                    >
                        Remove
                    </Button>
                </div>
            </form>
        </div>

        <Dialog v-model:open="asking">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Remove the preview address?</DialogTitle>
                    <DialogDescription>
                        The preview button goes away and open previews end.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="asking = false">
                        Keep it
                    </Button>
                    <Button
                        variant="destructive"
                        :disabled="removing"
                        @click="remove"
                    >
                        <Spinner v-if="removing" />
                        Remove it
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </PageBody>
</template>
