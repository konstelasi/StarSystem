// Shared contract between the schema layer (PHP) and the model builder UI.
// Keep these shapes in sync with the server; both sides build to them.

// Field-type descriptor: FieldTypeRegistry::toArray(), sent to the builder palette and inspector
export type FieldTypeDescriptor = {
    key: string; // 'text', 'select', …
    label: string;
    icon: string; // lucide icon name
    category:
        | 'basic'
        | 'choice'
        | 'number'
        | 'date'
        | 'rich'
        | 'media'
        | 'advanced';
    settings: SettingDescriptor[]; // drives the inspector
    storage: {
        declaredType: 'string' | 'int' | 'numeric' | 'datetime';
        canFilter: boolean;
    }; // may depend on settings; server recomputes
};
export type SettingDescriptor = {
    key: string;
    label: string;
    help?: string;
    input:
        | 'text'
        | 'number'
        | 'boolean'
        | 'select'
        | 'options_source'
        | 'string_list'
        | 'model_link'
        | 'field'
        | 'choice_list';
    default: unknown;
    choices?: { value: string; label: string }[];
};
export type OptionsSource = {
    kind: 'static';
    options: { value: string; label: string }[];
};

// A relation field's `target` setting: the model it links to, as ss_models.id,
// and the field of that model (ss_fields.id) that names its entries
export type ModelLink = { model: number | null; label_field: string | null };

// How the entry pages name a linked entry: EntryLinks::labels()
export type LinkLabel = {
    label: string;
    state: 'ok' | 'trashed' | 'missing' | 'hidden';
};

// Model schema: ModelSchema::toJson(), also the JSON tab and the export format
export type ModelSchemaJson = {
    version: 1;
    model: { slug: string; label: string; icon?: string; group?: string };
    layout: LayoutBlock[]; // metadata only
    fields: FieldSpecJson[]; // array order = position
};
export type LayoutBlock = {
    id: string;
    kind: 'section' | 'tabs' | 'columns';
    label?: string;
    slots: { id: string; label?: string }[];
};
export type FieldSpecJson = {
    uuid: string;
    key: string;
    label: string;
    type: string;
    helper?: string;
    required: boolean;
    filterable: boolean;
    shown_in_list: boolean;
    layout_slot: string | null; // LayoutBlock slot id, or null = top level
    settings: Record<string, unknown>;
};

// A value of a block type: App\Blocks\BlockField::toArray()
export type BlockFieldJson = {
    key: string;
    label: string;
    type: string;
    helper: string | null;
    required: boolean;
    settings: Record<string, unknown>;
    link_text: string | null; // the key of the value that holds a link's words
};

// A kind of block: App\Blocks\BlockType::toArray(), the `blockTypes` page prop
export type BlockTypeJson = {
    key: string;
    label: string;
    description: string;
    icon: string; // lucide icon name
    fields: BlockFieldJson[];
    offered?: boolean; // false when a new block of it can't be added here
};

// One block in the value of a blocks field
export type Block = {
    id: string;
    type: string;
    data: Record<string, unknown>;
    hidden?: true; // kept, and shown to no visitor. No key when it is shown.
};

// A model a relation field can link to, with the fields that could name its
// entries: the builder's `models` prop
export type BuilderModel = {
    id: number;
    label: string;
    fields: Pick<
        FieldSpecJson,
        'uuid' | 'key' | 'label' | 'type' | 'settings'
    >[];
};

// Busy state per field, for badges: SchemaManager::states()
export type FieldState =
    | 'ready'
    | 'indexing'
    | 'renaming'
    | 'retyping'
    | 'deleting'
    | 'waiting';

// SchemaManager::preview(): the two-step save
export type SavePreview = {
    operations: {
        op:
            | 'metadata'
            | 'add'
            | 'rename'
            | 'retype'
            | 'promote'
            | 'demote'
            | 'delete';
        field_uuid: string | null;
        summary: string;
        note: string | null;
        affects_existing_data: boolean;
        destructive: boolean;
    }[];
    errors: { field_uuid: string | null; message: string }[];
};
