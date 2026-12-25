type Errors = Record<string, string>;

const BESIDE_A_BOX = /^types\.\d+\.(label|slug)$/;

/**
 * What the server said about one new model. It numbers its errors by the list
 * that was sent, which leaves out the kinds of content that weren't ticked.
 */
export function errorsFor(
    errors: Errors,
    sent: string[],
    type: string,
): { label?: string; slug?: string } {
    const at = sent.indexOf(type);

    return {
        label: errors[`types.${at}.label`],
        slug: errors[`types.${at}.slug`],
    };
}

/** The first error that has no box of its own to stand beside. */
export const otherError = (errors: Errors): string | undefined =>
    Object.entries(errors).find(([key]) => !BESIDE_A_BOX.test(key))?.[1];
