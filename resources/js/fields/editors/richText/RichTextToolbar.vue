<script setup lang="ts">
import {
    Bold,
    ChevronDown,
    Code,
    CodeXml,
    ImagePlus,
    Italic,
    Link as LinkIcon,
    List,
    ListOrdered,
    Minus,
    Quote,
    Redo2,
    SquareCode,
    Strikethrough,
    Table as TableIcon,
    Trash2,
    Underline,
    Undo2,
} from '@lucide/vue';
import { NodeSelection } from '@tiptap/pm/state';
import type { ChainedCommands, Editor } from '@tiptap/vue-3';
import { ToolbarButton, ToolbarRoot } from 'reka-ui';
import { computed, nextTick, ref, useId, useTemplateRef, watch } from 'vue';
import type { Component } from 'vue';
import FilePicker from '@/components/files/FilePicker.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAbilities } from '@/composables/useAbilities';
import { linkAddress } from '@/fields/editors/richText/address';
import { removePictureFrame } from '@/fields/editors/richText/extensions';
import type { StoredFile } from '@/types/files';

const props = defineProps<{ editor: Editor; controls: string }>();
const emit = defineEmits<{ source: [] }>();

const { can } = useAbilities();
const id = useId();
const bar = useTemplateRef<InstanceType<typeof ToolbarRoot>>('bar');

type Command = (chain: ChainedCommands) => ChainedCommands;
type Tool = {
    label: string;
    icon: Component;
    run: Command;
    /** Set for a button that is on or off. */
    active?: boolean;
    disabled?: boolean;
    keys?: string;
};

const mac = /Mac|iPhone|iPad/.test(navigator.userAgent);
const keys = (combination: string) =>
    mac
        ? combination
              .replace('Mod', '⌘')
              .replace('Shift', '⇧')
              .replace(/\+/g, '')
        : combination.replace('Mod', 'Ctrl');

const inCode = computed(() => props.editor.isActive('codeBlock'));
const inTable = computed(() => props.editor.isActive('table'));

const mark = (
    name: string,
    label: string,
    icon: Component,
    combination?: string,
): Tool => ({
    label,
    icon,
    run: (chain) => chain.toggleMark(name),
    active: props.editor.isActive(name),
    disabled: inCode.value,
    keys: combination,
});

const groups = computed((): Tool[][] => [
    [
        mark('bold', 'Bold', Bold, 'Mod+B'),
        mark('italic', 'Italic', Italic, 'Mod+I'),
        mark('underline', 'Underline', Underline, 'Mod+U'),
        mark('strike', 'Strike through', Strikethrough, 'Mod+Shift+S'),
        mark('code', 'Code in a line', Code, 'Mod+E'),
    ],
    [
        {
            label: 'Bullet list',
            icon: List,
            run: (chain) => chain.toggleBulletList(),
            active: props.editor.isActive('bulletList'),
            keys: 'Mod+Shift+8',
        },
        {
            label: 'Numbered list',
            icon: ListOrdered,
            run: (chain) => chain.toggleOrderedList(),
            active: props.editor.isActive('orderedList'),
            keys: 'Mod+Shift+7',
        },
        {
            label: 'Quote',
            icon: Quote,
            run: (chain) => chain.toggleBlockquote(),
            active: props.editor.isActive('blockquote'),
            keys: 'Mod+Shift+B',
        },
        {
            label: 'Code block',
            icon: SquareCode,
            run: (chain) => chain.toggleCodeBlock(),
            active: inCode.value,
        },
        {
            label: 'Horizontal line',
            icon: Minus,
            run: (chain) => chain.setHorizontalRule(),
        },
    ],
]);

const historyTools = computed((): Tool[] => [
    {
        label: 'Undo',
        icon: Undo2,
        run: (chain) => chain.undo(),
        disabled: !props.editor.can().undo(),
        keys: 'Mod+Z',
    },
    {
        label: 'Redo',
        icon: Redo2,
        run: (chain) => chain.redo(),
        disabled: !props.editor.can().redo(),
        keys: 'Mod+Shift+Z',
    },
]);

const title = (tool: Tool) =>
    tool.keys ? `${tool.label} (${keys(tool.keys)})` : tool.label;

/**
 * A click puts the cursor back in the text. A key press leaves the focus on
 * the button, so several can be used in a row.
 */
function use(run: Command, event?: MouseEvent) {
    const chain = props.editor.chain();
    run(event?.detail === 0 ? chain : chain.focus()).run();
}

const LEVELS = [2, 3, 4] as const;

const style = computed(() => {
    const level = props.editor.getAttributes('heading').level as
        | number
        | undefined;

    return props.editor.isActive('heading') && level
        ? `Heading ${level}`
        : 'Paragraph';
});

const tableActions: { label: string; run: Command }[] = [
    { label: 'Add a row above', run: (chain) => chain.addRowBefore() },
    { label: 'Add a row below', run: (chain) => chain.addRowAfter() },
    { label: 'Add a column before', run: (chain) => chain.addColumnBefore() },
    { label: 'Add a column after', run: (chain) => chain.addColumnAfter() },
    {
        label: 'Switch the heading row on or off',
        run: (chain) => chain.toggleHeaderRow(),
    },
    { label: 'Delete this row', run: (chain) => chain.deleteRow() },
    { label: 'Delete this column', run: (chain) => chain.deleteColumn() },
];

/** After a menu item the cursor goes to the text, not back to the button. */
let choseItem = false;

function choose(run: Command) {
    choseItem = true;
    run(props.editor.chain()).run();
}

function afterMenu(event: Event) {
    if (choseItem) {
        event.preventDefault();
        choseItem = false;
        props.editor.commands.focus();
    }
}

// Links

const linking = ref(false);
const address = ref('');
const linkText = ref('');
const linkError = ref('');
const needsText = ref(false);
const addressInput = useTemplateRef<InstanceType<typeof Input>>('addressInput');

async function openLink() {
    if (inCode.value) {
        return;
    }

    const { selection } = props.editor.state;
    address.value =
        (props.editor.getAttributes('link').href as string | null) ?? '';
    linkText.value = '';
    linkError.value = '';
    needsText.value = selection.empty && !props.editor.isActive('link');
    linking.value = true;
    await nextTick();
    (addressInput.value?.$el as HTMLInputElement | undefined)?.focus();
}

function closeLink() {
    linking.value = false;
    props.editor.commands.focus();
}

function applyLink() {
    const href = linkAddress(address.value);

    if (href === null) {
        linkError.value =
            'Type a web address, an email address, or a page of this site such as /about.';

        return;
    }

    const chain = props.editor.chain().focus();

    if (needsText.value) {
        chain
            .insertContent({
                type: 'text',
                text: linkText.value.trim() || address.value.trim(),
                marks: [{ type: 'link', attrs: { href } }],
            })
            .run();
    } else {
        chain.extendMarkRange('link').setLink({ href }).run();
    }

    linking.value = false;
}

function removeLink() {
    props.editor.chain().focus().extendMarkRange('link').unsetLink().run();
    linking.value = false;
}

// Pictures

const picking = ref(false);
const alt = ref('');

const picture = computed(() => {
    const { selection } = props.editor.state;

    return selection instanceof NodeSelection &&
        selection.node.type.name === 'image'
        ? {
              at: selection.from,
              alt: (selection.node.attrs.alt as string) ?? '',
          }
        : null;
});

watch(picture, (current) => (alt.value = current?.alt ?? ''), {
    immediate: true,
});

function insertPicture(files: StoredFile[]) {
    const file = files[0];

    if (!file) {
        return;
    }

    props.editor
        .chain()
        .command(({ tr, state }) => {
            // Without the host, so the text still works after a move to
            // another domain.
            const node = state.schema.nodes.image.create({
                src: new URL(file.url, window.location.href).pathname,
                alt: file.alt ?? '',
            });
            tr.replaceSelectionWith(node);
            const { $from } = tr.selection;

            if ($from.nodeBefore?.type === node.type) {
                // Selected, so its alternative text can be written next.
                tr.setSelection(
                    NodeSelection.create(tr.doc, $from.pos - node.nodeSize),
                );
            }

            tr.scrollIntoView();

            return true;
        })
        .run();
}

function saveAlt(event: Event) {
    const current = picture.value;
    const typed = (event.target as HTMLInputElement).value.trim();

    if (current === null || current.alt === typed) {
        return;
    }

    props.editor
        .chain()
        .command(({ tr }) => {
            tr.setNodeAttribute(current.at, 'alt', typed);

            return true;
        })
        .run();
}

function removePicture() {
    if (!removePictureFrame(props.editor)) {
        props.editor.commands.deleteSelection();
    }

    props.editor.commands.focus();
}

defineExpose({
    openLink,
    focus: () =>
        (bar.value?.$el as HTMLElement | undefined)
            ?.querySelector<HTMLElement>('button:not([disabled])')
            ?.focus(),
});
</script>

<template>
    <div class="border-b">
        <ToolbarRoot
            ref="bar"
            class="flex flex-wrap items-center gap-0.5 bg-muted/50 px-1.5 py-1"
            aria-label="Formatting"
            :aria-controls="controls"
            loop
        >
            <DropdownMenu>
                <ToolbarButton as-child>
                    <DropdownMenuTrigger as-child>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="w-32 justify-between font-normal"
                            :aria-label="`Text style, now ${style}`"
                        >
                            {{ style }} <ChevronDown />
                        </Button>
                    </DropdownMenuTrigger>
                </ToolbarButton>
                <DropdownMenuContent
                    align="start"
                    @close-auto-focus="afterMenu"
                >
                    <DropdownMenuItem
                        @select="choose((chain) => chain.setParagraph())"
                    >
                        Paragraph
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        v-for="level in LEVELS"
                        :key="level"
                        class="font-semibold"
                        @select="choose((chain) => chain.setHeading({ level }))"
                    >
                        Heading {{ level }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>

            <template v-for="(group, index) in groups" :key="index">
                <span
                    class="mx-1 h-5 w-px shrink-0 bg-border"
                    aria-hidden="true"
                />
                <ToolbarButton
                    v-for="tool in group"
                    :key="tool.label"
                    as-child
                    :disabled="tool.disabled"
                >
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        class="aria-pressed:bg-accent aria-pressed:text-primary"
                        :aria-label="tool.label"
                        :aria-pressed="tool.active"
                        :title="title(tool)"
                        :disabled="tool.disabled"
                        @mousedown.prevent
                        @click="use(tool.run, $event)"
                    >
                        <component :is="tool.icon" />
                    </Button>
                </ToolbarButton>
            </template>

            <span class="mx-1 h-5 w-px shrink-0 bg-border" aria-hidden="true" />
            <ToolbarButton as-child :disabled="inCode">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    class="aria-pressed:bg-accent aria-pressed:text-primary"
                    aria-label="Link"
                    :aria-pressed="editor.isActive('link')"
                    :title="`Link (${keys('Mod+K')})`"
                    :disabled="inCode"
                    @mousedown.prevent
                    @click="openLink"
                >
                    <LinkIcon />
                </Button>
            </ToolbarButton>
            <ToolbarButton v-if="can('media.view')" as-child :disabled="inCode">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    aria-label="Picture"
                    title="Picture"
                    aria-haspopup="dialog"
                    :disabled="inCode"
                    @mousedown.prevent
                    @click="picking = true"
                >
                    <ImagePlus />
                </Button>
            </ToolbarButton>
            <DropdownMenu>
                <ToolbarButton as-child :disabled="inCode">
                    <DropdownMenuTrigger as-child :disabled="inCode">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            :class="{ 'bg-accent text-primary': inTable }"
                            aria-label="Table"
                            title="Table"
                        >
                            <TableIcon />
                        </Button>
                    </DropdownMenuTrigger>
                </ToolbarButton>
                <DropdownMenuContent
                    align="start"
                    @close-auto-focus="afterMenu"
                >
                    <DropdownMenuItem
                        v-if="!inTable"
                        @select="
                            choose((chain) =>
                                chain.insertTable({
                                    rows: 3,
                                    cols: 3,
                                    withHeaderRow: true,
                                }),
                            )
                        "
                    >
                        Insert a table of 3 by 3
                    </DropdownMenuItem>
                    <template v-else>
                        <DropdownMenuItem
                            v-for="action in tableActions"
                            :key="action.label"
                            @select="choose(action.run)"
                        >
                            {{ action.label }}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant="destructive"
                            @select="choose((chain) => chain.deleteTable())"
                        >
                            Delete the table
                        </DropdownMenuItem>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>

            <span class="mx-1 h-5 w-px shrink-0 bg-border" aria-hidden="true" />
            <ToolbarButton
                v-for="tool in historyTools"
                :key="tool.label"
                as-child
                :disabled="tool.disabled"
            >
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="tool.label"
                    :title="title(tool)"
                    :disabled="tool.disabled"
                    @mousedown.prevent
                    @click="use(tool.run, $event)"
                >
                    <component :is="tool.icon" />
                </Button>
            </ToolbarButton>
            <ToolbarButton as-child>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="ml-auto font-normal text-muted-foreground"
                    @click="emit('source')"
                >
                    <CodeXml /> HTML source
                </Button>
            </ToolbarButton>
        </ToolbarRoot>

        <div
            v-if="linking"
            class="grid gap-2 border-t px-3 py-2"
            role="group"
            aria-label="Link"
            @keydown.esc.stop.prevent="closeLink"
            @keydown.enter.prevent="applyLink"
        >
            <div class="flex flex-wrap items-end gap-2">
                <div class="grid min-w-48 flex-1 gap-1.5">
                    <Label :for="`${id}-address`">Address</Label>
                    <Input
                        :id="`${id}-address`"
                        ref="addressInput"
                        v-model="address"
                        class="h-8"
                        inputmode="url"
                        placeholder="https://example.com"
                        :aria-invalid="linkError !== '' || undefined"
                        :aria-describedby="
                            linkError ? `${id}-address-error` : undefined
                        "
                    />
                </div>
                <div v-if="needsText" class="grid min-w-48 flex-1 gap-1.5">
                    <Label :for="`${id}-text`">Text to show</Label>
                    <Input :id="`${id}-text`" v-model="linkText" class="h-8" />
                </div>
                <!-- Enter on a button presses it, so it stops here. -->
                <div class="flex gap-2" @keydown.enter.stop>
                    <Button type="button" size="sm" @click="applyLink">
                        {{
                            editor.isActive('link') ? 'Change link' : 'Add link'
                        }}
                    </Button>
                    <Button
                        v-if="editor.isActive('link')"
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="removeLink"
                    >
                        Remove link
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        @click="closeLink"
                    >
                        Cancel
                    </Button>
                </div>
            </div>
            <p
                v-if="linkError"
                :id="`${id}-address-error`"
                class="text-sm text-destructive"
                role="alert"
            >
                {{ linkError }}
            </p>
        </div>

        <div
            v-if="picture"
            class="flex flex-wrap items-end gap-2 border-t px-3 py-2"
            role="group"
            aria-label="Picture"
        >
            <div class="grid min-w-48 flex-1 gap-1.5">
                <Label :for="`${id}-alt`">Alternative text</Label>
                <Input
                    :id="`${id}-alt`"
                    v-model="alt"
                    class="h-8"
                    placeholder="What the picture shows"
                    :aria-describedby="`${id}-alt-help`"
                    @change="saveAlt"
                    @keydown.enter.prevent="saveAlt"
                />
            </div>
            <Button
                type="button"
                size="sm"
                variant="outline"
                @click="removePicture"
            >
                <Trash2 /> Remove picture
            </Button>
            <p
                :id="`${id}-alt-help`"
                class="w-full text-xs text-muted-foreground"
            >
                Read aloud to people who can't see the picture. Leave it empty
                when the picture is only decoration.
            </p>
        </div>

        <FilePicker
            v-model:open="picking"
            :accept="['image']"
            title="Choose a picture"
            @select="(_, files) => insertPicture(files)"
        />
    </div>
</template>
