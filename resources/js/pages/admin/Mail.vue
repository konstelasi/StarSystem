<script setup lang="ts">
import { Form, Head, router, useForm } from '@inertiajs/vue3';
import { AlertTriangle } from '@lucide/vue';
import { ref } from 'vue';
import MailController from '@/actions/App/Http/Controllers/Admin/MailController';
import InputError from '@/components/InputError.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { mail } from '@/routes/admin';

const props = defineProps<{
    /** Where the settings in use come from. */
    source: 'page' | 'env' | 'none';
    settings: {
        host: string;
        port: number;
        security: string;
        username: string | null;
        from_address: string;
        from_name: string;
    } | null;
    hasPassword: boolean;
    testAddress: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Mail', href: mail() }],
    },
});

/** The port follows the security choice until the owner types another. */
const usualPorts: Record<string, number> = { tls: 587, ssl: 465, none: 25 };
const security = ref(props.settings?.security ?? 'tls');
const port = ref<number | string>(props.settings?.port ?? 587);

function chooseSecurity(value: string) {
    if (Number(port.value) === usualPorts[security.value]) {
        port.value = usualPorts[value];
    }

    security.value = value;
}

const test = useForm<{ test?: string }>({});

const sendTest = () =>
    test.post(MailController.test().url, { preserveScroll: true });

const removing = ref(false);

function remove() {
    // The boxes must not go on showing what was removed, or the next save
    // would put it all back.
    router.delete(MailController.destroy().url, { preserveState: false });
}
</script>

<template>
    <Head title="Mail" />

    <PageBody class="max-w-2xl">
        <PageHeader
            title="Mail"
            description="The mail server that sends invitations and password reset links. Your host or mail provider gives you these details."
        />

        <Alert v-if="source === 'none'">
            <AlertTriangle />
            <AlertTitle>Email isn't set up</AlertTitle>
            <AlertDescription>
                Nothing is emailed yet. Links have to be copied and sent by
                hand.
            </AlertDescription>
        </Alert>

        <p v-else-if="source === 'env'" class="text-sm text-muted-foreground">
            Mail is set up in the <code>.env</code> file on the server. Settings
            saved here take its place.
        </p>

        <Form
            v-bind="MailController.update.form()"
            :reset-on-success="['password']"
            class="grid gap-4"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-4 sm:grid-cols-[1fr_7rem]">
                <div class="grid content-start gap-2">
                    <Label for="host">Server</Label>
                    <Input
                        id="host"
                        name="host"
                        :default-value="settings?.host"
                        placeholder="mail.example.com"
                        autocomplete="off"
                        required
                    />
                    <InputError :message="errors.host" />
                </div>
                <div class="grid content-start gap-2">
                    <Label for="port">Port</Label>
                    <Input
                        id="port"
                        v-model="port"
                        type="number"
                        name="port"
                        min="1"
                        max="65535"
                        required
                    />
                    <InputError :message="errors.port" />
                </div>
            </div>

            <div class="grid gap-2">
                <Label for="security">Security</Label>
                <Select
                    name="security"
                    :model-value="security"
                    @update:model-value="
                        (value) => chooseSecurity(String(value))
                    "
                >
                    <SelectTrigger id="security" class="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="tls">STARTTLS (usual)</SelectItem>
                        <SelectItem value="ssl">TLS from the start</SelectItem>
                        <SelectItem value="none">None</SelectItem>
                    </SelectContent>
                </Select>
                <InputError :message="errors.security" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid content-start gap-2">
                    <Label for="username">User name</Label>
                    <Input
                        id="username"
                        name="username"
                        :default-value="settings?.username ?? ''"
                        autocomplete="off"
                    />
                    <InputError :message="errors.username" />
                </div>
                <div class="grid content-start gap-2">
                    <Label for="password">Password</Label>
                    <PasswordInput
                        id="password"
                        name="password"
                        autocomplete="new-password"
                        :placeholder="
                            hasPassword ? 'Saved. Leave empty to keep it.' : ''
                        "
                    />
                    <InputError :message="errors.password" />
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid content-start gap-2">
                    <Label for="from_name">Sender name</Label>
                    <Input
                        id="from_name"
                        name="from_name"
                        :default-value="settings?.from_name"
                        required
                    />
                    <InputError :message="errors.from_name" />
                </div>
                <div class="grid content-start gap-2">
                    <Label for="from_address">Sender address</Label>
                    <Input
                        id="from_address"
                        type="email"
                        name="from_address"
                        :default-value="settings?.from_address"
                        required
                    />
                    <InputError :message="errors.from_address" />
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <Button :disabled="processing">Save</Button>
                <Button
                    v-if="source === 'page'"
                    type="button"
                    variant="ghost"
                    @click="removing = true"
                >
                    Remove these settings
                </Button>
            </div>
        </Form>

        <section v-if="source !== 'none'" class="grid gap-2 border-t pt-4">
            <p class="text-sm text-muted-foreground">
                Send a message to {{ testAddress }} with the saved settings.
            </p>
            <div>
                <Button
                    variant="outline"
                    :disabled="test.processing"
                    @click="sendTest"
                >
                    Send a test email
                </Button>
            </div>
            <InputError :message="test.errors.test" />
        </section>

        <Dialog v-model:open="removing">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Remove the mail settings?</DialogTitle>
                    <DialogDescription>
                        The server, the user name and the password saved on this
                        page are deleted. Mail then follows the
                        <code>.env</code> file on the server, and nothing is
                        emailed if that sets up no mail server.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button variant="destructive" @click="remove">
                        Remove
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </PageBody>
</template>
