<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { PlusCircle, Trash2 } from '@lucide/vue';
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
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    Spinner,
} from '@starsystem/ui';
import { computed, nextTick, ref } from 'vue';
import BusinessSection from './BusinessSection.vue';
import type { BusinessForm } from './BusinessSection.vue';
import ContactSection from './ContactSection.vue';
import type { ContactFields } from './ContactSection.vue';
import LookSection from './LookSection.vue';
import OldAddressesSection from './OldAddressesSection.vue';
import {
    addressFields,
    descriptionFields,
    entryAddress,
    forSaving,
    imageFields,
    leftOutOfOrder,
    menuFields,
    NEWEST_FIRST,
    newRoute,
    orderChoices,
    orderedByDate,
    orderValue,
    titleFields,
    withModel,
    withOrder,
} from './siteRoutes';
import type { SiteField, SiteModel, SiteRoute } from './siteRoutes';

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

/** Stands for no field of its own, since a choice can't be empty. */
const AUTOMATIC = 'automatic';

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

function chooseModel(position: number, value: unknown) {
    const model = modelOf(Number(value));
    const row = form.routes[position];

    if (model !== undefined && row !== undefined) {
        form.routes[position] = withModel(row, model, modelOf(row.model_id));
    }
}

function chooseOrder(position: number, value: unknown) {
    const row = form.routes[position];

    if (typeof value === 'string' && row !== undefined) {
        form.routes[position] = withOrder(row, value, modelOf(row.model_id));
    }
}

function picked(value: unknown): string | null {
    return typeof value === 'string' && value !== AUTOMATIC ? value : null;
}

function mark(field: SiteField): string {
    return field.indexed ? field.label : `${field.label} (still being indexed)`;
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

                <fieldset
                    v-for="(route, position) in form.routes"
                    :key="position"
                    class="frontend-row"
                    :disabled="!editable"
                >
                    <legend class="frontend-legend">
                        {{ modelOf(route.model_id)?.label ?? 'Model' }}
                    </legend>

                    <p
                        v-if="modelOf(route.model_id)?.public === false"
                        class="frontend-help"
                    >
                        This model is private, so this address shows nothing
                        until it is made public under Public access.
                    </p>

                    <div class="frontend-fields">
                        <div class="frontend-field">
                            <Label :for="`model-${position}`">Model</Label>
                            <Select
                                :model-value="
                                    route.model_id === null
                                        ? undefined
                                        : String(route.model_id)
                                "
                                @update:model-value="
                                    (value) => chooseModel(position, value)
                                "
                            >
                                <SelectTrigger
                                    :id="`model-${position}`"
                                    class="frontend-wide"
                                >
                                    <SelectValue
                                        placeholder="Choose a model…"
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="model in modelsFor(route)"
                                        :key="model.id"
                                        :value="String(model.id)"
                                    >
                                        {{ model.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div class="frontend-field">
                            <Label :for="`path-${position}`">Address</Label>
                            <div class="frontend-path">
                                <span class="frontend-slash">/</span>
                                <Input
                                    :id="`path-${position}`"
                                    v-model="route.path"
                                    autocomplete="off"
                                    spellcheck="false"
                                    placeholder="Leave empty for pages like /about"
                                />
                            </div>
                            <p class="frontend-note">
                                Entries appear at
                                <code>{{ entryAddress(route) }}</code>
                            </p>
                        </div>

                        <div class="frontend-field">
                            <Label :for="`slug-${position}`"
                                >Field that holds the address</Label
                            >
                            <Select
                                :model-value="route.slug_field ?? undefined"
                                @update:model-value="
                                    (value) =>
                                        (route.slug_field = value as string)
                                "
                            >
                                <SelectTrigger
                                    :id="`slug-${position}`"
                                    class="frontend-wide"
                                >
                                    <SelectValue
                                        placeholder="Choose a field…"
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="field in addressFields(
                                            modelOf(route.model_id),
                                        )"
                                        :key="field.uuid"
                                        :value="field.uuid"
                                    >
                                        {{ mark(field) }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <p
                                v-if="
                                    addressFields(modelOf(route.model_id))
                                        .length === 0
                                "
                                class="frontend-note"
                            >
                                This model has no required, filterable text
                                field. Add one in the builder.
                            </p>
                        </div>

                        <div class="frontend-field">
                            <Label :for="`title-${position}`"
                                >Field that names an entry</Label
                            >
                            <Select
                                :model-value="route.title_field ?? undefined"
                                @update:model-value="
                                    (value) =>
                                        (route.title_field = value as string)
                                "
                            >
                                <SelectTrigger
                                    :id="`title-${position}`"
                                    class="frontend-wide"
                                >
                                    <SelectValue
                                        placeholder="Choose a field…"
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="field in titleFields(
                                            modelOf(route.model_id),
                                        )"
                                        :key="field.uuid"
                                        :value="field.uuid"
                                    >
                                        {{ field.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div class="frontend-field">
                            <Label :for="`label-${position}`"
                                >Name in the menu</Label
                            >
                            <Input
                                :id="`label-${position}`"
                                v-model="route.label"
                                autocomplete="off"
                            />
                        </div>

                        <div class="frontend-field">
                            <Label :for="`described-${position}`"
                                >Description in search results</Label
                            >
                            <Select
                                :model-value="
                                    route.description_field ?? AUTOMATIC
                                "
                                @update:model-value="
                                    (value) =>
                                        (route.description_field =
                                            picked(value))
                                "
                            >
                                <SelectTrigger
                                    :id="`described-${position}`"
                                    class="frontend-wide"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem :value="AUTOMATIC">
                                        Automatic
                                    </SelectItem>
                                    <SelectItem
                                        v-for="field in descriptionFields(
                                            modelOf(route.model_id),
                                        )"
                                        :key="field.uuid"
                                        :value="field.uuid"
                                    >
                                        {{ field.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <p class="frontend-note">
                                Automatic takes the start of the entry's text.
                            </p>
                        </div>

                        <div class="frontend-field">
                            <Label :for="`pictured-${position}`"
                                >Picture in shared links</Label
                            >
                            <Select
                                :model-value="route.image_field ?? AUTOMATIC"
                                @update:model-value="
                                    (value) =>
                                        (route.image_field = picked(value))
                                "
                            >
                                <SelectTrigger
                                    :id="`pictured-${position}`"
                                    class="frontend-wide"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem :value="AUTOMATIC">
                                        Automatic
                                    </SelectItem>
                                    <SelectItem
                                        v-for="field in imageFields(
                                            modelOf(route.model_id),
                                        )"
                                        :key="field.uuid"
                                        :value="field.uuid"
                                    >
                                        {{ field.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <p class="frontend-note">
                                Automatic takes the entry's first picture.
                            </p>
                        </div>
                    </div>

                    <Label v-if="route.path !== ''" class="frontend-check">
                        <Checkbox
                            :model-value="route.list"
                            @update:model-value="
                                (on) => (route.list = on === true)
                            "
                        />
                        Show a list of its entries at /{{ route.path }}
                    </Label>

                    <div v-else class="frontend-field">
                        <Label :for="`home-${position}`">Home page entry</Label>
                        <Input
                            :id="`home-${position}`"
                            :model-value="route.home_slug ?? ''"
                            autocomplete="off"
                            spellcheck="false"
                            placeholder="The address of the entry shown at /"
                            @update:model-value="
                                (value) =>
                                    (route.home_slug =
                                        String(value) === ''
                                            ? null
                                            : String(value))
                            "
                        />
                    </div>

                    <div
                        v-if="route.path !== '' && route.list"
                        class="frontend-field"
                    >
                        <Label :for="`order-${position}`"
                            >Order of the list</Label
                        >
                        <Select
                            :model-value="orderValue(route)"
                            @update:model-value="
                                (value) => chooseOrder(position, value)
                            "
                        >
                            <SelectTrigger
                                :id="`order-${position}`"
                                class="frontend-wide"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem :value="NEWEST_FIRST">
                                    Newest first
                                </SelectItem>
                                <SelectItem
                                    v-for="choice in orderChoices(
                                        modelOf(route.model_id),
                                    )"
                                    :key="choice.value"
                                    :value="choice.value"
                                >
                                    {{ choice.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p
                            v-if="leftOutOfOrder(modelOf(route.model_id))"
                            class="frontend-note"
                        >
                            Only filterable fields can be chosen.
                        </p>

                        <template
                            v-if="orderedByDate(route, modelOf(route.model_id))"
                        >
                            <Label class="frontend-check">
                                <Checkbox
                                    :model-value="route.hide_past"
                                    @update:model-value="
                                        (on) => (route.hide_past = on === true)
                                    "
                                />
                                Leave out what is over
                            </Label>
                            <p class="frontend-note">
                                An entry is left out the day after its date, and
                                so is one without a date.
                            </p>
                        </template>
                    </div>

                    <div v-if="route.path === ''" class="frontend-field">
                        <Label :for="`menu-${position}`"
                            >Box that puts a page in the menu (optional)</Label
                        >
                        <Select
                            v-if="
                                menuFields(modelOf(route.model_id)).length > 0
                            "
                            :model-value="route.menu_field ?? AUTOMATIC"
                            @update:model-value="
                                (value) => (route.menu_field = picked(value))
                            "
                        >
                            <SelectTrigger
                                :id="`menu-${position}`"
                                class="frontend-wide"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem :value="AUTOMATIC">
                                    None
                                </SelectItem>
                                <SelectItem
                                    v-for="field in menuFields(
                                        modelOf(route.model_id),
                                    )"
                                    :key="field.uuid"
                                    :value="field.uuid"
                                >
                                    {{ mark(field) }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p class="frontend-note">
                            {{
                                menuFields(modelOf(route.model_id)).length > 0
                                    ? 'Pages with this box ticked are listed in the menu, oldest first, up to 8.'
                                    : 'Add a tick box to the model and make it filterable to use this.'
                            }}
                        </p>
                    </div>

                    <InputError :message="form.errors[`routes.${position}`]" />

                    <div v-if="editable">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="removeRow(position)"
                        >
                            <Trash2 />
                            Remove this address
                        </Button>
                    </div>
                </fieldset>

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
