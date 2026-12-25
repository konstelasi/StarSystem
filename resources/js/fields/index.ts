import { usePage } from '@inertiajs/vue3';
import type { Component } from 'vue';
import BlocksField from '@/fields/blocks.vue';
import CheckboxField from '@/fields/checkbox.vue';
import CheckboxesField from '@/fields/checkboxes.vue';
import CodeField from '@/fields/code.vue';
import ColorField from '@/fields/color.vue';
import DatetimeField from '@/fields/datetime.vue';
import EmailField from '@/fields/email.vue';
import FileField from '@/fields/file.vue';
import HiddenField from '@/fields/hidden.vue';
import NumberField from '@/fields/number.vue';
import UnknownField from '@/fields/parts/UnknownField.vue';
import RadioField from '@/fields/radio.vue';
import RangeField from '@/fields/range.vue';
import RelationField from '@/fields/relation.vue';
import RichTextField from '@/fields/rich_text.vue';
import SelectField from '@/fields/select.vue';
import TextField from '@/fields/text.vue';
import TextareaField from '@/fields/textarea.vue';
import UrlField from '@/fields/url.vue';
import { moduleComponent } from '@/lib/moduleComponent';

export type { FieldRendererProps } from '@/fields/support';
export { formValue, initialValue } from '@/fields/values';

/**
 * Field type key → renderer. The builder preview and the entry forms both
 * render through this map. Every renderer takes
 * `{ field, modelValue, error?, disabled? }` and emits `update:modelValue`.
 */
export const fieldRenderers: Record<string, Component> = {
    text: TextField,
    email: EmailField,
    url: UrlField,
    color: ColorField,
    hidden: HiddenField,
    radio: RadioField,
    select: SelectField,
    number: NumberField,
    range: RangeField,
    checkbox: CheckboxField,
    datetime: DatetimeField,
    textarea: TextareaField,
    rich_text: RichTextField,
    code: CodeField,
    checkboxes: CheckboxesField,
    file: FileField,
    relation: RelationField,
    blocks: BlocksField,
};

/** Where a module type's component is, as the pages with fields send it. */
type FieldComponents = Record<string, { src: string; component: string }>;

export function rendererFor(type: string): Component {
    if (fieldRenderers[type]) {
        return fieldRenderers[type];
    }

    const components = usePage().props.fieldComponents as
        | FieldComponents
        | undefined;
    const added = components?.[type];

    return added ? moduleComponent(added.src, added.component) : UnknownField;
}

export function hasRenderer(type: string): boolean {
    return type in fieldRenderers;
}
