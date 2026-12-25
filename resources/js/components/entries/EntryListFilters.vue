<script setup lang="ts">
/**
 * The filters of an entry list. What is typed here is applied together, by the
 * Apply button or Enter, so the list isn't read again at every keystroke.
 */
import { ListFilter, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import EntryPicker from '@/components/entries/EntryPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { EntryFilters, FilterField, FilterValues } from '@/types/entries';

const props = defineProps<{ filters: EntryFilters }>();

const emit = defineEmits<{
    apply: [values: FilterValues, state: string | null];
}>();

/** A select can't hold an empty value, so this one stands for no filter. */
const ANY = 'any:';

type Draft = { text: string; from: string; to: string; name: string };

const drafts = ref<Record<string, Draft>>({});
const state = ref(ANY);

/** Starts over from what the list is filtered by now. */
function reset() {
    drafts.value = Object.fromEntries(
        props.filters.fields.map((field) => {
            const value = props.filters.values[field.key];
            const range = typeof value === 'object' ? value : {};

            return [
                field.key,
                {
                    text: typeof value === 'string' ? value : '',
                    from: range.from ?? '',
                    to: range.to ?? '',
                    name: field.link?.text ?? '',
                },
            ];
        }),
    );
    state.value = props.filters.state ?? ANY;
}

watch(() => props.filters, reset, { immediate: true });

const applied = computed(
    () =>
        Object.keys(props.filters.values).length +
        (props.filters.state ? 1 : 0),
);

const open = ref(applied.value > 0);

const available = computed(
    () => props.filters.fields.length > 0 || props.filters.hasState,
);

function apply() {
    const values: FilterValues = {};

    for (const field of props.filters.fields) {
        const draft = drafts.value[field.key];

        if (field.kind === 'number' || field.kind === 'date') {
            const range: { from?: string; to?: string } = {};

            // A number input hands over a number once somebody types in it.
            if (String(draft.from) !== '') {
                range.from = String(draft.from);
            }

            if (String(draft.to) !== '') {
                range.to = String(draft.to);
            }

            if (range.from !== undefined || range.to !== undefined) {
                values[field.key] = range;
            }
        } else if (draft.text !== '' && draft.text !== ANY) {
            values[field.key] = draft.text;
        }
    }

    emit('apply', values, state.value === ANY ? null : state.value);
}

/** The options of a field picked from a list. */
function options(field: FilterField) {
    return field.kind === 'boolean'
        ? [
              { value: 'yes', label: 'Ticked' },
              { value: 'no', label: 'Not ticked' },
          ]
        : (field.options ?? []);
}

const picking = ref<string | null>(null);

function pick(key: string, items: { id: number; label: string }[]) {
    drafts.value[key].text = items[0] ? String(items[0].id) : '';
    drafts.value[key].name = items[0]?.label ?? '';
}

const waitingText = 'This field is still being indexed. Try again in a minute.';
</script>

<template>
    <div v-if="available" class="contents">
        <Button
            size="sm"
            variant="outline"
            :aria-expanded="open"
            aria-controls="entry-filters"
            @click="open = !open"
        >
            <ListFilter />
            Filters{{ applied ? ` (${applied})` : '' }}
        </Button>

        <form
            v-show="open"
            id="entry-filters"
            class="order-last grid w-full gap-4 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-3"
            @submit.prevent="apply"
        >
            <div v-if="filters.hasState" class="grid content-start gap-1.5">
                <Label for="filter-state">State</Label>
                <Select v-model="state" :disabled="filters.stateWaits">
                    <SelectTrigger id="filter-state" class="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="ANY">Any state</SelectItem>
                        <SelectItem value="draft">Draft</SelectItem>
                        <SelectItem value="published">Published</SelectItem>
                    </SelectContent>
                </Select>
                <p
                    v-if="filters.stateWaits"
                    class="text-xs text-muted-foreground"
                >
                    {{ waitingText }}
                </p>
            </div>

            <template v-for="field in filters.fields" :key="field.key">
                <fieldset
                    v-if="field.kind === 'number' || field.kind === 'date'"
                    class="grid content-start gap-1.5"
                    :disabled="field.waiting"
                >
                    <legend class="mb-1.5 text-sm leading-none font-medium">
                        {{ field.label }}
                    </legend>
                    <div class="flex items-center gap-2">
                        <Input
                            v-model="drafts[field.key].from"
                            :type="field.kind"
                            :step="field.kind === 'number' ? 'any' : undefined"
                            :aria-label="`${field.label} from`"
                            :placeholder="
                                field.kind === 'number' ? 'From' : undefined
                            "
                        />
                        <span class="text-sm text-muted-foreground">to</span>
                        <Input
                            v-model="drafts[field.key].to"
                            :type="field.kind"
                            :step="field.kind === 'number' ? 'any' : undefined"
                            :aria-label="`${field.label} up to`"
                            :placeholder="
                                field.kind === 'number' ? 'To' : undefined
                            "
                        />
                    </div>
                    <p
                        v-if="field.waiting"
                        class="text-xs text-muted-foreground"
                    >
                        {{ waitingText }}
                    </p>
                </fieldset>

                <div v-else class="grid content-start gap-1.5">
                    <Label :for="`filter-${field.key}`">
                        {{ field.label }}
                    </Label>

                    <Input
                        v-if="field.kind === 'text'"
                        :id="`filter-${field.key}`"
                        v-model="drafts[field.key].text"
                        :disabled="field.waiting"
                        maxlength="200"
                        placeholder="Begins with"
                    />

                    <div v-else-if="field.link" class="flex gap-1">
                        <Button
                            :id="`filter-${field.key}`"
                            type="button"
                            variant="outline"
                            class="min-w-0 flex-1 justify-start font-normal"
                            :disabled="field.waiting"
                            @click="picking = field.key"
                        >
                            <span class="truncate">
                                {{
                                    drafts[field.key].text
                                        ? drafts[field.key].name
                                        : 'Any entry'
                                }}
                            </span>
                        </Button>
                        <Button
                            v-if="drafts[field.key].text"
                            type="button"
                            variant="ghost"
                            size="icon"
                            :aria-label="`Clear ${field.label}`"
                            @click="drafts[field.key].text = ''"
                        >
                            <X />
                        </Button>
                        <EntryPicker
                            :open="picking === field.key"
                            :model-id="field.link.model_id"
                            :label-field="field.link.label_field"
                            :selected="
                                drafts[field.key].text
                                    ? [Number(drafts[field.key].text)]
                                    : []
                            "
                            @select="(items) => pick(field.key, items)"
                            @update:open="
                                (isOpen) => !isOpen && (picking = null)
                            "
                        />
                    </div>

                    <Select
                        v-else
                        :model-value="drafts[field.key].text || ANY"
                        :disabled="field.waiting"
                        @update:model-value="
                            drafts[field.key].text = String($event)
                        "
                    >
                        <SelectTrigger
                            :id="`filter-${field.key}`"
                            class="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="ANY">Any</SelectItem>
                            <SelectItem
                                v-for="option in options(field)"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>

                    <p
                        v-if="field.waiting"
                        class="text-xs text-muted-foreground"
                    >
                        {{ waitingText }}
                    </p>
                </div>
            </template>

            <div class="col-span-full flex gap-2">
                <Button type="submit" size="sm">Apply filters</Button>
                <Button
                    v-if="applied"
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="emit('apply', {}, null)"
                >
                    Clear filters
                </Button>
            </div>
        </form>
    </div>
</template>
