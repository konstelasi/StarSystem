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
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import AddressRow from './AddressRow.vue';
import BusinessSection from './BusinessSection.vue';
import type { BusinessForm } from './BusinessSection.vue';
import ContactSection from './ContactSection.vue';
import type { ContactFields } from './ContactSection.vue';
import LookSection from './LookSection.vue';
import type { MenuLine } from './menuOrder';
import MenuSection from './MenuSection.vue';
import OldAddressesSection from './OldAddressesSection.vue';
import { pagesToChoose } from './sitePages';
import type { PageList } from './sitePages';
import { forSaving, newRoute } from './siteRoutes';
import type { SiteModel, SiteRoute } from './siteRoutes';
import SiteTabs from './SiteTabs.vue';
import { tabFromHash, tabsWithErrors } from './siteTabs';
import type { TabName } from './siteTabs';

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
    /** The pages at the saved root address, or null when there are none to offer. */
    pages: PageList | null;
    /** The menu after Home, as visitors get it now. */
    menu: MenuLine[];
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
    menu: string[];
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
    menu: [],
});

/** What the form was loaded with, so a page renamed meanwhile isn't undone. */
const loaded = () => ({
    home: props.routes.find((row) => row.path === '')?.home_slug ?? '',
    contact: props.contact.page,
});
let was = loaded();

/** The saved page's address, when visitors can't find it and it is still the one typed. */
const missingPage = computed(() =>
    !props.contact_shown && form.contact.page === props.contact.page
        ? props.contact.page
        : null,
);

/** The form sits on a page at the root, so a model has to have that address. */
const hasRoot = computed(() => form.routes.some((row) => row.path === ''));

/** The pages to choose the home page and the contact page from, or null to type. */
const choosable = computed(() =>
    pagesToChoose(props.pages, props.routes, form.routes),
);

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

/** A choice between themes shows only when there is something to choose or put right. */
const themeChoice = computed(() => {
    const theme = props.themes.find((row) => row.name === chosen.value);

    return (
        props.themes.length > 1 ||
        theme === undefined ||
        theme.block_problems.length > 0 ||
        form.errors.theme !== undefined
    );
});

const tab = ref<TabName>('look');
const refusedTabs = computed(() => tabsWithErrors(Object.keys(form.errors)));

/** The open tab is kept in the address, so a reload or a link opens it again. */
function keepInAddress() {
    // Inertia keeps the page's state in the history entry, so it is passed on.
    window.history.replaceState(window.history.state, '', `#${tab.value}`);
}

function openFromAddress() {
    tab.value = tabFromHash(window.location.hash) ?? tab.value;
}

watch(tab, keepInAddress);

onMounted(() => {
    openFromAddress();
    window.addEventListener('hashchange', openFromAddress);
});
onUnmounted(() => window.removeEventListener('hashchange', openFromAddress));

function chooseTheme(name: unknown) {
    if (typeof name === 'string') {
        form.theme = name === props.defaultTheme ? null : name;
    }
}

const formElement = ref<HTMLFormElement | null>(null);
const addresses = ref<HTMLElement | null>(null);

/** A key of its own for each row, so "Set up" stays with its row when one above it goes. */
let lastKey = 0;
const rowKeys = ref(props.routes.map(() => ++lastKey));
const added = new Set<number>();

async function addRow() {
    const model = free.value[0];

    if (model !== undefined) {
        added.add(++lastKey);
        rowKeys.value.push(lastKey);
        form.routes.push(
            newRoute(
                model,
                form.routes.map((row) => row.path),
            ),
        );

        await nextTick();
        addresses.value
            ?.querySelector<HTMLElement>(`#path-${form.routes.length - 1}`)
            ?.focus();
    }
}

async function removeRow(position: number) {
    form.routes.splice(position, 1);
    rowKeys.value.splice(position, 1);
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

/** A refused field can be in another tab, or far above the button that was pressed. */
async function showFirstRefusal() {
    tab.value = refusedTabs.value[0] ?? tab.value;
    await nextTick();

    const root = formElement.value;

    if (root === null) {
        return;
    }

    // InputError hides itself while it has nothing to say.
    const messages = Array.from(
        root.querySelectorAll<HTMLElement>('p.text-destructive'),
    ).filter((message) => message.parentElement?.style.display !== 'none');

    for (const details of root.querySelectorAll('details')) {
        details.open ||=
            details.closest('[data-refused]') !== null ||
            messages.some((message) => details.contains(message));
    }

    const first = messages.find((message) => message.offsetParent !== null);

    first
        ?.closest('.frontend-field, fieldset')
        ?.querySelector<HTMLElement>(
            'input:not([type="color"]), textarea, button',
        )
        ?.focus({ preventScroll: true });
    first?.scrollIntoView({ block: 'center' });
}

/** The server may have kept a newer address than the form sent. */
async function takeSaved() {
    // The page's new props have to reach this component first.
    await nextTick();
    was = loaded();
    form.contact.page = was.contact;

    const root = form.routes.find((row) => row.path === '');

    if (root !== undefined) {
        root.home_slug = was.home === '' ? null : was.home;
    }

    form.defaults();
}

function save() {
    form.transform(({ menu, ...data }) => ({
        ...data,
        routes: data.routes.map(forSaving),
        was,
        // Left out unless it was changed, so the saved order stays.
        ...(menu.length > 0 ? { menu } : {}),
    })).put(props.save_url, {
        preserveScroll: true,
        onSuccess: async () => {
            // The page now has the saved order to show.
            form.menu = [];
            // And it comes back without the tab in its address.
            keepInAddress();
            await takeSaved();
        },
        onError: () => {
            void showFirstRefusal();
            // The tab is chosen by now, and the address lost it here too.
            keepInAddress();
        },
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
            <SiteTabs v-model="tab" :refused="refusedTabs" />

            <div
                v-show="tab === 'look'"
                id="site-panel-look"
                class="frontend-panel"
                role="tabpanel"
                aria-labelledby="site-tab-look"
            >
                <section class="frontend-section" data-test="site-theme">
                    <h2 class="frontend-heading">Theme</h2>
                    <p class="frontend-help">
                        <a :href="guide_url"
                            >Read the guide to making a theme</a
                        >
                    </p>

                    <p v-if="themes.length === 0" class="frontend-help">
                        No theme is installed. Copy a theme folder into the
                        themes folder on the server.
                    </p>
                    <p v-else-if="!themeChoice">
                        The site uses the theme
                        <span class="frontend-strong">{{
                            themes[0].title
                        }}</span
                        >.
                    </p>
                    <RadioGroup
                        v-else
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
            </div>

            <div
                v-show="tab === 'business'"
                id="site-panel-business"
                class="frontend-panel"
                role="tabpanel"
                aria-labelledby="site-tab-business"
            >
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
                    :pages="choosable"
                    :drafts="pages?.drafts === true"
                    :hidden-by="hidesForm"
                    :missing-page="missingPage"
                    :mail="mail"
                    :may-choose-recipient="may_choose_recipient"
                />
            </div>

            <div
                v-show="tab === 'pages'"
                id="site-panel-pages"
                class="frontend-panel"
                role="tabpanel"
                aria-labelledby="site-tab-pages"
            >
                <MenuSection
                    v-model="form.menu"
                    :lines="menu"
                    :errors="form.errors"
                    :disabled="!editable"
                />

                <section
                    ref="addresses"
                    class="frontend-section"
                    data-test="site-addresses"
                >
                    <div class="frontend-intro">
                        <h2 class="frontend-heading" tabindex="-1">
                            Addresses
                        </h2>
                        <p class="frontend-help">
                            Each row gives a public model an address on the
                            site. Its entries appear under that address, so with
                            the address <code>blog</code> an entry whose address
                            field says <code>hello</code> is at
                            <code>/blog/hello</code>. Give one model no address
                            and its entries sit right after your domain, such as
                            <code>/about</code>. A model needs a required,
                            filterable text field for the address.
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
                        :key="rowKeys[position]"
                        v-model="form.routes[position]"
                        :position="position"
                        :models="models"
                        :choices="modelsFor(route)"
                        :pages="choosable"
                        :drafts="pages?.drafts === true"
                        :editable="editable"
                        :error="form.errors[`routes.${position}`]"
                        :fresh="added.has(rowKeys[position])"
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
            </div>

            <div
                v-show="tab === 'search'"
                id="site-panel-search"
                class="frontend-panel"
                role="tabpanel"
                aria-labelledby="site-tab-search"
            >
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
                            One or two sentences on what the site is about.
                            Search engines can show them under the home page,
                            and so can an app where somebody shares its link.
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
                            Turn this off while the site is still being built.
                            It only asks search engines to stay away and hides
                            nothing from people, who can open every public page
                            as before.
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
                            nothing a visitor can't already read. Turning this
                            off doesn't stop an assistant from reading the
                            ordinary pages.
                        </p>
                    </div>
                </section>
            </div>

            <div v-if="editable" class="frontend-savebar">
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
