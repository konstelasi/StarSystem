<script setup lang="ts">
import {
    AlignLeft,
    Blocks,
    Box,
    Calendar,
    CircleDot,
    CircleQuestionMark,
    Code,
    Columns2,
    EyeOff,
    Hash,
    Image,
    Images,
    Link,
    Link2,
    List,
    ListChecks,
    Mail,
    Newspaper,
    Palette,
    Paperclip,
    Pilcrow,
    Quote,
    RectangleHorizontal,
    SlidersHorizontal,
    SquareCheck,
    Type,
    PanelLeft,
    PanelTop,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed } from 'vue';

/**
 * Field types name their icon by lucide name. Bundling every lucide icon
 * would be heavy, so known names map here and anything else gets a box.
 */
const icons: Record<string, Component> = {
    'align-left': AlignLeft,
    blocks: Blocks,
    calendar: Calendar,
    'circle-dot': CircleDot,
    'circle-question-mark': CircleQuestionMark,
    code: Code,
    'columns-2': Columns2,
    'eye-off': EyeOff,
    hash: Hash,
    image: Image,
    images: Images,
    link: Link,
    'link-2': Link2,
    list: List,
    'list-checks': ListChecks,
    mail: Mail,
    newspaper: Newspaper,
    palette: Palette,
    'panel-left': PanelLeft,
    'panel-top': PanelTop,
    paperclip: Paperclip,
    pilcrow: Pilcrow,
    quote: Quote,
    'rectangle-horizontal': RectangleHorizontal,
    'sliders-horizontal': SlidersHorizontal,
    'square-check': SquareCheck,
    type: Type,
};

const props = defineProps<{ name: string | undefined }>();

const icon = computed(() => (props.name && icons[props.name]) || Box);
</script>

<template>
    <component :is="icon" aria-hidden="true" />
</template>
