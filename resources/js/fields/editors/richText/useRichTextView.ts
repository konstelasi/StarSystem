import { computed, ref, shallowRef } from 'vue';
import type { CheckedHtml } from '@/fields/editors/richText/html';

type Check = (html: string) => CheckedHtml;

/**
 * Whether a text is shown formatted or as HTML source. It opens formatted
 * only when the editor would give back equivalent HTML. Looking at a text
 * either way never changes it, only typing does.
 */
export function useRichTextView() {
    const check = shallowRef<Check | null>(null);
    const failed = ref(false);
    const view = ref<'formatted' | 'source'>('source');
    const checked = shallowRef<CheckedHtml | null>(null);
    /** What the formatted view would lose, when that is why it isn't shown. */
    const lost = ref<string[]>([]);
    /** Goes up each time a text is opened, so the editor starts afresh. */
    const opened = ref(0);

    function show(result: CheckedHtml) {
        checked.value = result;
        lost.value = [];
        view.value = 'formatted';
        opened.value++;
    }

    /** Opens a text that came from outside, such as the stored value. */
    function open(html: string) {
        if (check.value === null) {
            return;
        }

        const result = check.value(html);

        if (result.same) {
            show(result);
        } else {
            view.value = 'source';
            lost.value = result.lost;
        }
    }

    return {
        failed,
        view,
        checked,
        lost,
        opened,
        loading: computed(() => check.value === null && !failed.value),

        /** Called once the editor has loaded, with the text as it is then. */
        start(loaded: Check, html: string) {
            check.value = loaded;
            open(html);
        },

        open,

        showSource() {
            view.value = 'source';
            lost.value = [];
        },

        /** Shows the text formatted after the person read what gets lost. */
        showAnyway(html: string) {
            if (check.value !== null) {
                show(check.value(html));
            }
        },
    };
}
