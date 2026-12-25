<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { PlusCircle, Trash2 } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import type { Language } from '@/components/LanguageSelect.vue';
import PageBody from '@/components/PageBody.vue';
import PageHeader from '@/components/PageHeader.vue';
import TimezoneInput from '@/components/TimezoneInput.vue';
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
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { edit, update } from '@/routes/admin/site-settings';

const props = defineProps<{
    siteName: string;
    /** The main domain is the first one. */
    domains: string[];
    mainDomain: string | null;
    timezone: string;
    timezones: string[];
    locale: string;
    languages: Language[];
    /** The domain the person opened this page at. */
    currentHost: string;
    /** Whether a domain that is not listed gets "not found". */
    onlyListedAnswer: boolean;
    editable: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Site settings', href: edit() }],
    },
});

const form = useForm<{
    name: string;
    timezone: string;
    locale: string;
    domains: string[];
    main: number;
}>({
    name: props.siteName,
    timezone: props.timezone,
    locale: props.locale,
    domains: [...props.domains],
    main: 0,
});

useLeaveGuard(computed(() => form.isDirty));

/** Errors for a line of the list arrive as "domains.0". */
const errorFor = (key: string) =>
    (form.errors as Record<string, string | undefined>)[key];

const newMain = computed(() =>
    (form.domains[form.main] ?? '').trim().toLowerCase(),
);

/**
 * Whether saving would send links and visitors somewhere the person has not
 * just shown to work, which opening this page at that domain would have.
 */
const risky = computed(
    () =>
        newMain.value !== (props.mainDomain ?? '') &&
        newMain.value !== props.currentHost,
);

const confirming = ref(false);

async function add() {
    form.domains.push('');
    await nextTick();
    document.getElementById(`domain-${form.domains.length - 1}`)?.focus();
}

function remove(position: number) {
    form.domains.splice(position, 1);

    if (form.main > position) {
        form.main -= 1;
    } else if (form.main === position) {
        // The server refuses a list whose main domain was removed, so the
        // person has to choose another one first.
        form.main = -1;
    }
}

function save() {
    confirming.value = false;

    form.transform((data) => ({
        name: data.name,
        timezone: data.timezone,
        locale: data.locale,
        domains: data.domains,
        main: data.domains[data.main] ?? '',
    })).put(update().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults({
                name: props.siteName,
                timezone: props.timezone,
                locale: props.locale,
                domains: [...props.domains],
                main: 0,
            });
            form.reset();
        },
    });
}

function submit() {
    if (risky.value && newMain.value !== '') {
        confirming.value = true;
    } else {
        save();
    }
}
</script>

<template>
    <Head title="Site settings" />

    <PageBody>
        <PageHeader
            title="Site settings"
            description="What this site is called, its language, time zone and domains."
        />

        <form class="grid max-w-2xl gap-8" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="name">Name</Label>
                <Input
                    id="name"
                    v-model="form.name"
                    required
                    maxlength="255"
                    :disabled="!editable"
                />
                <p class="text-xs text-muted-foreground">
                    Shown in the admin, in emails and in browser titles.
                </p>
                <InputError :message="form.errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="timezone">Time zone</Label>
                <TimezoneInput
                    id="timezone"
                    v-model="form.timezone"
                    :zones="timezones"
                    :disabled="!editable"
                />
                <p class="text-xs text-muted-foreground">
                    Dates on the website are shown in it. In the admin, you see
                    them in your own zone.
                </p>
                <InputError :message="form.errors.timezone" />
            </div>

            <div class="grid gap-2">
                <Label for="locale">Language</Label>
                <LanguageSelect
                    id="locale"
                    v-model="form.locale"
                    :languages="languages"
                    :disabled="!editable"
                />
                <p class="text-xs text-muted-foreground">
                    The language your content is in. Browsers, search engines
                    and screen readers use it, and dates are written in it. The
                    admin stays in English.
                </p>
                <InputError :message="form.errors.locale" />
            </div>

            <section class="grid gap-3">
                <h2 class="text-base">Domains</h2>
                <p class="text-sm text-muted-foreground">
                    Enter each one alone, such as toko.example. The main domain
                    goes into emailed links, and public pages opened at another
                    listed domain are sent to it. You are at
                    <span class="text-foreground">{{ currentHost }}</span> now.
                </p>

                <RadioGroup
                    :model-value="String(form.main)"
                    :disabled="!editable"
                    @update:model-value="(value) => (form.main = Number(value))"
                >
                    <div
                        v-for="(domain, position) in form.domains"
                        :key="position"
                        class="grid gap-1.5"
                    >
                        <div class="flex items-center gap-3">
                            <Input
                                :id="`domain-${position}`"
                                v-model="form.domains[position]"
                                :aria-label="`Domain ${position + 1}`"
                                :disabled="!editable"
                                autocapitalize="off"
                                spellcheck="false"
                            />
                            <label class="flex items-center gap-2 text-sm">
                                <RadioGroupItem :value="String(position)" />
                                Main
                            </label>
                            <Button
                                v-if="editable"
                                type="button"
                                variant="ghost"
                                size="icon"
                                :disabled="form.domains.length === 1"
                                :aria-label="`Remove ${domain || 'this domain'}`"
                                @click="remove(position)"
                            >
                                <Trash2 />
                            </Button>
                        </div>
                        <InputError
                            :message="errorFor(`domains.${position}`)"
                        />
                    </div>
                </RadioGroup>

                <InputError :message="form.errors.domains" />
                <InputError :message="form.errors.main" />

                <Button
                    v-if="editable"
                    type="button"
                    variant="outline"
                    class="justify-self-start"
                    @click="add"
                >
                    <PlusCircle />
                    Add a domain
                </Button>

                <p
                    v-if="onlyListedAnswer"
                    class="text-xs text-muted-foreground"
                >
                    This install holds several sites, so a domain that is not
                    listed here shows "not found".
                </p>
            </section>

            <Button
                v-if="editable"
                type="submit"
                class="justify-self-start"
                :disabled="form.processing"
            >
                <Spinner v-if="form.processing" />
                Save
            </Button>
        </form>

        <Dialog v-model:open="confirming">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        Change the main domain to {{ newMain }}?
                    </DialogTitle>
                    <DialogDescription>
                        Emailed links will use it and visitors will be sent to
                        it. Check that {{ newMain }} already opens this site. If
                        it does not, the admin still works at {{ currentHost }},
                        so you can come back here and change it.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="confirming = false">
                        Cancel
                    </Button>
                    <Button @click="save">Change it</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </PageBody>
</template>
