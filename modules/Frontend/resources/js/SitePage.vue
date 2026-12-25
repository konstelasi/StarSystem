<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { PlusCircle } from '@lucide/vue';
import {
    Button,
    Checkbox,
    Input,
    InputError,
    Label,
    LeaveGuard,
    PageBody,
    PageHeader,
    RadioGroup,
    RadioGroupItem,
    Spinner,
} from '@starsystem/ui';
import { computed, nextTick, ref } from 'vue';
import AddressRow from './AddressRow.vue';
import BusinessSection from './BusinessSection.vue';
import type { BusinessForm } from './BusinessSection.vue';
import ContactSection from './ContactSection.vue';
import type { ContactFields } from './ContactSection.vue';
import LookSection from './LookSection.vue';
import OldAddressesSection from './OldAddressesSection.vue';
import { forSaving, newRoute } from './siteRoutes';
import type { SiteModel, SiteRoute } from './siteRoutes';

type ThemeRow = {
    name: string;
    title: string;
    version: string;
    description: string;
    author: string;
    shows_contact_form: boolean;
    /** Why blocks of the theme in use are left out. Empty for the others. */
    block_problems: string[];
};

const props = defineProps<{
    themes: ThemeRow[];
    /** Folders in the themes folder that are not usable, with why. */
    broken: { folder: string; message: string }[];
    /** The theme the site chose, or null for the default one. */
    theme: string | null;
    defaultTheme: string;
    /** What the site says about itself. */
    description: string;
    mostDescription: number;
    /** Whether search engines may list the site. */
    search: boolean;
    /** Whether each page is offered as Markdown too. */
    assistants: boolean;
    business: BusinessForm;
    contact: ContactFields;
    /** False when the chosen page isn't one visitors can find. */
    contact_shown: boolean;
    /** Whether the install can send email. */
    mail: boolean;
    /** Whether the account may choose where new messages are sent. */
    may_choose_recipient: boolean;
    logo: string | null;
    logo_url: string | null;
    color: string | null;
    routes: SiteRoute[];
    /** The owner's old addresses, one a line. */
    oldAddresses: string;
    models: SiteModel[];
    editable: boolean;
    save_url: string;
    /** Null when the account can't open the Public access page. */
    public_access_url: string | null;
    guide_url: string;
}>();

const form = useForm<{
    theme: string | null;
    description: string;
    search: boolean;
    assistants: boolean;
    business: BusinessForm;
    contact: ContactFields;
    logo: string;
    color: string;
    routes: SiteRoute[];
    old_addresses: string;
}>({
    theme: props.theme,
    description: props.description,
    search: props.search,
    assistants: props.assistants,
    business: { ...props.business },
    contact: { ...props.contact },
    logo: props.logo ?? '',
    color: props.color ?? '',
    routes: props.routes.map((route) => ({ ...route })),
    old_addresses: props.oldAddresses,
});

/** The saved page's address, when visitors can't find it and it is still the one typed. */
const missingPage = computed(() =>
    !props.contact_shown && form.contact.page === props.contact.page
        ? props.contact.page
        : null,
);

/** The form sits on a page at the root, so a model has to have that address. */
const hasRoot = computed(() => form.routes.some((row) => row.path === ''));

/** The theme shown as chosen: the default one while the site has none. */
const chosen = computed(() => form.theme ?? props.defaultTheme);

/** The chosen theme's name, when a page is to have the form and the theme never prints it. */
const hidesForm = computed(() => {
    const theme = props.themes.find((row) => row.name === chosen.value);

    return form.contact.page && theme && !theme.shows_contact_form
        ? theme.title
        : null;
});

const modelOf = (id: number | null): SiteModel | undefined =>
    props.models.find((model) => model.id === id);

const used = (model: SiteModel): boolean =>
    form.routes.some((row) => row.model_id === model.id);

/** Public models that no row uses yet, plus the one this row already has. */
const modelsFor = (route: SiteRoute) =>
    props.models.filter(
        (model) =>
            model.id === route.model_id || (model.public && !used(model)),
    );

const free = computed(() =>
    props.models.filter((model) => model.public && !used(model)),
);

const anyPublic = computed(() => props.models.some((model) => model.public));

function chooseTheme(name: unknown) {
    if (typeof name === 'string') {
        form.theme = name === props.defaultTheme ? null : name;
    }
}

const formElement = ref<HTMLFormElement | null>(null);
const addresses = ref<HTMLElement | null>(null);

async function addRow() {
    const model = free.value[0];

    if (model !== undefined) {
        form.routes.push(
            newRoute(
                model,
                form.routes.map((row) => row.path),
            ),
        );

        await nextTick();
        addresses.value
            ?.querySelector<HTMLElement>(`#model-${form.routes.length - 1}`)
            ?.focus();
    }
}

async function removeRow(position: number) {
    form.routes.splice(position, 1);
    await nextTick();

    // The button stays off while no public model is free, so the heading
    // takes the focus then.
    const add = addresses.value?.querySelector<HTMLButtonElement>(
        '[data-test="add-address"]',
    );
    const next =
        add && !add.disabled
            ? add
            : addresses.value?.querySelector<HTMLElement>('h2');

    next?.focus();
}

/** A refused field can be far above the button that was pressed. */
async function showFirstRefusal() {
    await nextTick();

    // InputError hides itself while it has nothing to say.
    Array.from(
        formElement.value?.querySelectorAll<HTMLElement>(
            'p.text-destructive',
        ) ?? [],
    )
        .find((message) => message.offsetParent !== null)
        ?.scrollIntoView({ block: 'center' });
}

function save() {
    form.transform((data) => ({
        ...data,
        routes: data.routes.map(forSaving),
    })).put(props.save_url, {
        preserveScroll: true,
        onError: () => void showFirstRefusal(),
    });
}
</script>

<template>
    <PageBody>
        <LeaveGuard :dirty="form.isDirty" />
        <PageHeader
            title="Website"
            description="The theme visitors see, what the site says about itself and the business behind it, and the address of each model on it."
        />

        <form ref="formElement" class="frontend-form" @submit.prevent="save">
            <section class="frontend-section" data-test="site-theme">
                <h2 class="frontend-heading">Theme</h2>
                <p class="frontend-help">
                    <a :href="guide_url">Read the guide to making a theme</a>
                </p>

                <RadioGroup
                    v-if="themes.length > 0"
                    :model-value="chosen"
                    :disabled="!editable"
                    class="frontend-themes"
                    aria-label="Theme"
                    @update:model-value="chooseTheme"
                >
                    <Label
                        v-for="theme in themes"
                        :key="theme.name"
                        class="frontend-theme"
                    >
                        <RadioGroupItem
                            :value="theme.name"
                            class="frontend-radio"
                        />
                        <span class="frontend-theme-text">
                            <span>
                                <span class="frontend-strong">{{
                                    theme.title
                                }}</span>
                                <span class="frontend-meta"
                                    >{{ theme.version
                                    }}<template v-if="theme.author">
                                        by {{ theme.author }}</template
                                    ></span
                                >
                            </span>
                            <span
                                v-if="theme.description"
                                class="frontend-help"
                                >{{ theme.description }}</span
                            >
                            <span
                                v-for="line in theme.block_problems"
                                :key="line"
                                class="frontend-help"
                                >{{ line }}</span
                            >
                        </span>
                    </Label>
                </RadioGroup>
                <p v-else class="frontend-help">
                    No theme is installed. Copy a theme folder into the themes
                    folder on the server.
                </p>
                <InputError :message="form.errors.theme" />

                <ul v-if="broken.length > 0" class="frontend-broken">
                    <li v-for="item in broken" :key="item.folder">
                        <code>{{ item.folder }}</code> isn't used.
                        {{ item.message }}
                    </li>
                </ul>
            </section>

            <LookSection
                v-model:logo="form.logo"
                v-model:color="form.color"
                :logo-url="logo_url"
                :errors="form.errors"
                :disabled="!editable"
            />

            <section class="frontend-section" data-test="site-found">
                <h2 class="frontend-heading">Being found</h2>

                <div class="frontend-field">
                    <Label for="site-description"
                        >Description of the site</Label
                    >
                    <textarea
                        id="site-description"
                        v-model="form.description"
                        class="frontend-textarea"
                        rows="2"
                        :maxlength="mostDescription"
                        :disabled="!editable"
                        placeholder="A family bakery in Yogyakarta."
                    />
                    <p class="frontend-note">
                        One or two sentences on what the site is about. Search
                        engines can show them under the home page, and so can an
                        app where somebody shares its link.
                    </p>
                    <InputError :message="form.errors.description" />
                </div>

                <div class="frontend-field">
                    <Label class="frontend-check">
                        <Checkbox
                            :model-value="form.search"
                            :disabled="!editable"
                            @update:model-value="
                                (on) => (form.search = on === true)
                            "
                        />
                        Let search engines list this site
                    </Label>
                    <p class="frontend-note">
                        Turn this off while the site is still being built. It
                        only asks search engines to stay away and hides nothing
                        from people, who can open every public page as before.
                    </p>
                </div>

                <div class="frontend-field">
                    <Label class="frontend-check">
                        <Checkbox
                            :model-value="form.assistants"
                            :disabled="!editable"
                            @update:model-value="
                                (on) => (form.assistants = on === true)
                            "
                        />
                        Offer pages to AI assistants as plain text
                    </Label>
                    <p class="frontend-note">
                        Each page can also be read without the theme at its
                        address with <code>.md</code> added, and
                        <code>/llms.txt</code> lists the pages. They show
                        nothing a visitor can't already read. Turning this off
                        doesn't stop an assistant from reading the ordinary
                        pages.
                    </p>
                </div>
            </section>

            <BusinessSection
                v-model="form.business"
                :errors="form.errors"
                :disabled="!editable"
            />

            <ContactSection
                v-model="form.contact"
                :errors="form.errors"
                :disabled="!editable"
                :has-root="hasRoot"
                :hidden-by="hidesForm"
                :missing-page="missingPage"
                :mail="mail"
                :may-choose-recipient="may_choose_recipient"
            />

            <section
                ref="addresses"
                class="frontend-section"
                data-test="site-addresses"
            >
                <div class="frontend-intro">
                    <h2 class="frontend-heading" tabindex="-1">Addresses</h2>
                    <p class="frontend-help">
                        Each row gives a public model an address on the site.
                        Its entries appear under that address, so with the
                        address <code>blog</code> an entry whose address field
                        says <code>hello</code> is at <code>/blog/hello</code>.
                        Give one model no address and its entries sit right
                        after your domain, such as <code>/about</code>. A model
                        needs a required, filterable text field for the address.
                    </p>
                </div>

                <p v-if="models.length === 0" class="frontend-help">
                    There are no models yet. Build one under Models first.
                </p>
                <p v-else-if="!anyPublic" class="frontend-help">
                    No model is public yet. Make one public under
                    <a v-if="public_access_url" :href="public_access_url"
                        >Public access</a
                    ><template v-else>Public access</template> first.
                </p>

                <AddressRow
                    v-for="(route, position) in form.routes"
                    :key="position"
                    v-model="form.routes[position]"
                    :position="position"
                    :models="models"
                    :choices="modelsFor(route)"
                    :editable="editable"
                    :error="form.errors[`routes.${position}`]"
                    @remove="removeRow(position)"
                />

                <InputError :message="form.errors.routes" />

                <div v-if="editable">
                    <Button
                        type="button"
                        variant="outline"
                        data-test="add-address"
                        :disabled="free.length === 0"
                        @click="addRow"
                    >
                        <PlusCircle />
                        Add an address
                    </Button>
                </div>
            </section>

            <OldAddressesSection
                v-model="form.old_addresses"
                :error="form.errors.old_addresses"
                :disabled="!editable"
            />

            <div v-if="editable" class="frontend-actions">
                <Button type="submit" :disabled="form.processing">
                    <Spinner v-if="form.processing" />
                    Save
                </Button>
                <p v-if="form.hasErrors" class="frontend-refused" role="alert">
                    Not saved. Check the message above.
                </p>
            </div>
        </form>
    </PageBody>
</template>
