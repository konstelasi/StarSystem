<script setup lang="ts">
import { Trash2 } from '@lucide/vue';
import {
    Button,
    Checkbox,
    Input,
    InputError,
    Label,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@starsystem/ui';
import PagePicker from './PagePicker.vue';
import type { RootPage } from './sitePages';
import {
    addressFields,
    descriptionFields,
    entryAddress,
    imageFields,
    leftOutOfOrder,
    menuFields,
    NEWEST_FIRST,
    orderChoices,
    orderedByDate,
    orderValue,
    titleFields,
    withModel,
    withOrder,
} from './siteRoutes';
import type { SiteField, SiteModel, SiteRoute } from './siteRoutes';

const props = defineProps<{
    position: number;
    models: SiteModel[];
    /** The models this row can take. */
    choices: SiteModel[];
    /** The pages the home page is chosen from, or null to type its address. */
    pages: RootPage[] | null;
    drafts: boolean;
    editable: boolean;
    error?: string;
    /** Added just now, so it starts with "Set up" open. */
    fresh: boolean;
}>();

const emit = defineEmits<{ remove: [] }>();

const route = defineModel<SiteRoute>({ required: true });

/** Stands for no field of its own, since a choice can't be empty. */
const AUTOMATIC = 'automatic';

const modelOf = (id: number | null): SiteModel | undefined =>
    props.models.find((model) => model.id === id);

function chooseModel(value: unknown) {
    const model = modelOf(Number(value));

    if (model !== undefined) {
        route.value = withModel(
            route.value,
            model,
            modelOf(route.value.model_id),
        );
    }
}

function chooseOrder(value: unknown) {
    if (typeof value === 'string') {
        route.value = withOrder(
            route.value,
            value,
            modelOf(route.value.model_id),
        );
    }
}

function picked(value: unknown): string | null {
    return typeof value === 'string' && value !== AUTOMATIC ? value : null;
}

function mark(field: SiteField): string {
    return field.indexed ? field.label : `${field.label} (still being indexed)`;
}
</script>

<template>
    <fieldset
        class="frontend-row"
        :disabled="!editable"
        :data-refused="error ? true : undefined"
    >
        <legend class="frontend-legend">
            {{ modelOf(route.model_id)?.label ?? 'Model' }}
        </legend>

        <p
            v-if="modelOf(route.model_id)?.public === false"
            class="frontend-help"
        >
            This model is private, so this address shows nothing until it is
            made public under Public access.
        </p>

        <div class="frontend-fields">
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
                <Label :for="`label-${position}`">Name in the menu</Label>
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
                @update:model-value="(on) => (route.list = on === true)"
            />
            Show a list of its entries at /{{ route.path }}
        </Label>

        <div v-else class="frontend-field">
            <Label :for="`home-${position}`">Home page</Label>
            <PagePicker
                :id="`home-${position}`"
                :model-value="route.home_slug ?? ''"
                :pages="pages"
                :drafts="drafts"
                none="No home page"
                placeholder="The address of the entry shown at /"
                @update:model-value="
                    (value) => (route.home_slug = value === '' ? null : value)
                "
            />
        </div>

        <div v-if="route.path !== '' && route.list" class="frontend-field">
            <Label :for="`order-${position}`">Order of the list</Label>
            <Select
                :model-value="orderValue(route)"
                @update:model-value="(value) => chooseOrder(value)"
            >
                <SelectTrigger :id="`order-${position}`" class="frontend-wide">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="NEWEST_FIRST">
                        Newest first
                    </SelectItem>
                    <SelectItem
                        v-for="choice in orderChoices(modelOf(route.model_id))"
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

            <template v-if="orderedByDate(route, modelOf(route.model_id))">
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
                    An entry is left out the day after its date, and so is one
                    without a date.
                </p>
            </template>
        </div>

        <details class="frontend-setup" :open="fresh">
            <summary class="frontend-summary">Set up</summary>
            <div class="frontend-section">
                <div class="frontend-fields">
                    <div class="frontend-field">
                        <Label :for="`model-${position}`">Model</Label>
                        <Select
                            :model-value="
                                route.model_id === null
                                    ? undefined
                                    : String(route.model_id)
                            "
                            @update:model-value="(value) => chooseModel(value)"
                        >
                            <SelectTrigger
                                :id="`model-${position}`"
                                class="frontend-wide"
                            >
                                <SelectValue placeholder="Choose a model…" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="model in choices"
                                    :key="model.id"
                                    :value="String(model.id)"
                                >
                                    {{ model.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <div class="frontend-field">
                        <Label :for="`slug-${position}`"
                            >Field that holds the address</Label
                        >
                        <Select
                            :model-value="route.slug_field ?? undefined"
                            @update:model-value="
                                (value) => (route.slug_field = value as string)
                            "
                        >
                            <SelectTrigger
                                :id="`slug-${position}`"
                                class="frontend-wide"
                            >
                                <SelectValue placeholder="Choose a field…" />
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
                            This model has no required, filterable text field.
                            Add one in the builder.
                        </p>
                    </div>

                    <div class="frontend-field">
                        <Label :for="`title-${position}`"
                            >Field that names an entry</Label
                        >
                        <Select
                            :model-value="route.title_field ?? undefined"
                            @update:model-value="
                                (value) => (route.title_field = value as string)
                            "
                        >
                            <SelectTrigger
                                :id="`title-${position}`"
                                class="frontend-wide"
                            >
                                <SelectValue placeholder="Choose a field…" />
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
                        <Label :for="`described-${position}`"
                            >Description in search results</Label
                        >
                        <Select
                            :model-value="route.description_field ?? AUTOMATIC"
                            @update:model-value="
                                (value) =>
                                    (route.description_field = picked(value))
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
                                (value) => (route.image_field = picked(value))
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

                <div v-if="route.path === ''" class="frontend-field">
                    <Label :for="`menu-${position}`"
                        >Box that puts a page in the menu (optional)</Label
                    >
                    <Select
                        v-if="menuFields(modelOf(route.model_id)).length > 0"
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
                            <SelectItem :value="AUTOMATIC"> None </SelectItem>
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
                                ? 'Pages with this box ticked are listed in the menu, up to 8. Set their order under Order of the menu.'
                                : 'Add a tick box to the model and make it filterable to use this.'
                        }}
                    </p>
                </div>
            </div>
        </details>

        <InputError :message="error" />

        <div v-if="editable">
            <Button
                type="button"
                variant="ghost"
                size="sm"
                @click="emit('remove')"
            >
                <Trash2 />
                Remove this address
            </Button>
        </div>
    </fieldset>
</template>
