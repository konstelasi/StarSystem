<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { PlusCircle, Trash2 } from '@lucide/vue';
import {
    Button,
    Checkbox,
    Input,
    InputError,
    Label,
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
import { computed } from 'vue';
import {
    addressFields,
    entryAddress,
    newRoute,
    titleFields,
    withModel,
} from './siteRoutes';
import type { SiteField, SiteModel, SiteRoute } from './siteRoutes';

type ThemeRow = {
    name: string;
    title: string;
    version: string;
    description: string;
    author: string;
};

const props = defineProps<{
    themes: ThemeRow[];
    /** Folders in the themes folder that are not usable, with why. */
    broken: { folder: string; message: string }[];
    /** The theme the site chose, or null for the default one. */
    theme: string | null;
    defaultTheme: string;
    routes: SiteRoute[];
    models: SiteModel[];
    editable: boolean;
    save_url: string;
    /** Null when the account can't open the Public access page. */
    public_access_url: string | null;
    guide_url: string;
}>();

const form = useForm<{ theme: string | null; routes: SiteRoute[] }>({
    theme: props.theme,
    routes: props.routes.map((route) => ({ ...route })),
});

/** The theme shown as chosen: the default one while the site has none. */
const chosen = computed(() => form.theme ?? props.defaultTheme);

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

function addRow() {
    const model = free.value[0];

    if (model !== undefined) {
        form.routes.push(
            newRoute(
                model,
                form.routes.map((row) => row.path),
            ),
        );
    }
}

function chooseModel(position: number, value: unknown) {
    const model = modelOf(Number(value));
    const row = form.routes[position];

    if (model !== undefined && row !== undefined) {
        form.routes[position] = withModel(row, model, modelOf(row.model_id));
    }
}

function mark(field: SiteField): string {
    return field.indexed ? field.label : `${field.label} (still being indexed)`;
}

function save() {
    form.put(props.save_url, { preserveScroll: true });
}
</script>

<template>
    <PageBody>
        <PageHeader
            title="Site"
            description="The theme visitors see, and the address of each model on the site."
        />

        <form class="frontend-form" @submit.prevent="save">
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

            <section class="frontend-section" data-test="site-addresses">
                <div class="frontend-intro">
                    <h2 class="frontend-heading">Addresses</h2>
                    <p class="frontend-help">
                        Each row gives a public model an address on the site.
                        Its entries appear under that address, so with the
                        address <code>blog</code> an entry whose address field
                        says <code>hello</code> is at <code>/blog/hello</code>.
                        Give one model no address and its entries sit at the
                        root, such as <code>/about</code>. A model needs a
                        required, filterable text field for the address.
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
                                    placeholder="Leave empty for the root"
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

                    <InputError :message="form.errors[`routes.${position}`]" />

                    <div v-if="editable">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="form.routes.splice(position, 1)"
                        >
                            <Trash2 />
                            Remove this address
                        </Button>
                    </div>
                </fieldset>

                <div v-if="editable">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="free.length === 0"
                        @click="addRow"
                    >
                        <PlusCircle />
                        Add an address
                    </Button>
                </div>
            </section>

            <div v-if="editable">
                <Button type="submit" :disabled="form.processing">
                    <Spinner v-if="form.processing" />
                    Save
                </Button>
            </div>
        </form>
    </PageBody>
</template>
